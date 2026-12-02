<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\OpeningStatus;
use App\Models\Applicant;
use App\Models\HiringOutboxEvent;
use App\Models\JobOpening;
use App\Services\Hiring\AutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class PublicApplyTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private JobOpening $opening;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);

        $this->opening = $this->makeOpening($this->makeStore(), $this->makeWorkflow(), [
            'title' => 'Crew Member',
            'location_label' => 'Downtown',
            'pay_min' => 15,
            'pay_max' => 18.5,
            'pay_period' => 'hour',
            'description' => '<p>Make pizza</p>',
        ]);
    }

    private function applyUrl(?JobOpening $opening = null): string
    {
        return '/api/v1/public/openings/'.($opening ?? $this->opening)->slug.'/apply';
    }

    private function body(array $overrides = []): array
    {
        $body = array_replace([
            'first_name' => 'Sam',
            'last_name' => 'Lee',
            'email' => 'sam@example.com',
            'phone' => '(555) 123-4567',
            'source' => 'qr',
            'started_at' => (int) (microtime(true) * 1000) - 10000,
            'answers' => ['age_18' => 'yes', 'availability' => 'weekends'],
        ], $overrides);

        return $body;
    }

    public function test_opening_shows_public_content_only(): void
    {
        $response = $this->getJson('/api/v1/public/openings/'.$this->opening->slug)->assertOk();

        $data = $response->json('data');
        $this->assertSame(
            ['slug', 'title', 'store_number', 'location_label', 'description', 'pay_min', 'pay_max', 'pay_period', 'employment_type', 'shift_type', 'availability_type', 'position', 'questions'],
            array_keys($data),
        );
        $this->assertSame('Crew Member', $data['title']);
        $this->assertSame('03759-00001', $data['store_number']);
        $this->assertSame(18.5, $data['pay_max']);
        $this->assertSame(['age_18', 'availability', 'worked_pizza'], array_column($data['questions'], 'key'));
    }

    public function test_unknown_and_draft_openings_are_404(): void
    {
        $this->getJson('/api/v1/public/openings/nope')->assertNotFound();

        $draft = $this->makeOpening($this->opening->store, $this->opening->workflow, ['status' => OpeningStatus::Draft]);
        $this->getJson('/api/v1/public/openings/'.$draft->slug)->assertNotFound();
        $this->postJson($this->applyUrl($draft), $this->body())->assertNotFound();
    }

    public function test_paused_closed_and_out_of_window_openings_are_410(): void
    {
        foreach ([
            ['status' => OpeningStatus::Paused],
            ['status' => OpeningStatus::Closed],
            ['opens_at' => now()->addDay()],
            ['closes_at' => now()->subMinute()],
        ] as $attributes) {
            $opening = $this->makeOpening($this->opening->store, $this->opening->workflow, $attributes);

            $this->getJson('/api/v1/public/openings/'.$opening->slug)
                ->assertStatus(410)
                ->assertExactJson(['message' => 'This job is no longer taking applications.']);
            $this->postJson($this->applyUrl($opening), $this->body())->assertStatus(410);
        }
    }

    public function test_apply_creates_the_applicant_and_everything_around_it(): void
    {
        $engine = $this->mock(AutomationEngine::class);
        $engine->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'entered_stage')->ordered();
        $engine->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'answers_submitted')->ordered();

        $response = $this->post($this->applyUrl(), $this->body() + [
            'resume' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $applicant = Applicant::query()->sole();
        $this->assertSame('https://portal.test/applicant/'.$applicant->portal_token, $response->json('data.portal_url'));
        $this->assertSame(40, strlen($applicant->portal_token));
        $this->assertSame(ApplicantStatus::Active, $applicant->status);
        $this->assertSame($this->opening->workflow->firstStage()->id, $applicant->hiring_workflow_stage_id);
        $this->assertSame('(555) 123-4567', $applicant->phone);
        $this->assertSame('qr', $applicant->source);
        $this->assertSame(['age_18' => 'yes', 'availability' => 'weekends'], $applicant->answers);
        $this->assertNotNull($applicant->stage_entered_at);

        $this->assertSame('cv.pdf', $applicant->resume_name);
        $this->assertStringStartsWith("applicant-files/{$applicant->id}/", $applicant->resume_path);
        Storage::disk('local')->assertExists($applicant->resume_path);

        $event = $applicant->events()->sole();
        $this->assertSame('applied', $event->type);
        $this->assertSame('applicant', $event->actor);
        $this->assertSame(['source' => 'qr'], $event->data);

        $created = HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.created')->sole();
        $this->assertSame($applicant->id, $created->payload['data']['applicant_id']);
        $this->assertSame($this->opening->id, $created->payload['data']['job_opening_id']);
        $this->assertSame('03759-00001', $created->payload['data']['store_number']);

        $notification = HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->sole()->payload['data'];
        $this->assertSame(['web'], $notification['channels']);
        $this->assertSame(['Hiring Manager', 'Hiring Specialist'], $notification['roles']);
        $this->assertSame(['03759-00001'], $notification['stores']);
        $this->assertSame('applicant_created', $notification['payload']['type']);
        $this->assertSame('New applicant', $notification['payload']['title']);
        $this->assertSame('Sam Lee applied for Crew Member.', $notification['payload']['body']);
        $this->assertSame("/operations/recruiting?applicant={$applicant->id}", $notification['payload']['action_url']);
    }

    public function test_the_portal_link_from_apply_works(): void
    {
        $response = $this->postJson($this->applyUrl(), $this->body())->assertCreated();
        $token = basename($response->json('data.portal_url'));

        $this->getJson('/api/v1/public/applicant/'.$token)
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Sam')
            ->assertJsonPath('data.next_step', 'waiting');
    }

    public function test_answer_files_are_stored_as_path_and_name(): void
    {
        $this->opening->workflow->firstStage()->update(['settings' => ['questions' => [
            ['key' => 'permit', 'label' => 'Work permit', 'type' => 'file', 'required' => true, 'options' => [], 'help' => null],
        ]]]);

        $this->post($this->applyUrl(), $this->body(['answers' => []]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('answers_files.permit');

        $this->post($this->applyUrl(), $this->body(['answers' => []]) + [
            'answers_files' => ['permit' => UploadedFile::fake()->create('permit.png', 50, 'image/png')],
        ], ['Accept' => 'application/json'])->assertCreated();

        $applicant = Applicant::query()->sole();
        $file = $applicant->answers['permit'];
        $this->assertSame('permit.png', $file['name']);
        $this->assertStringStartsWith("applicant-files/{$applicant->id}/", $file['path']);
        Storage::disk('local')->assertExists($file['path']);

        // The portal never shows the storage path.
        $token = $applicant->portal_token;
        $this->assertStringNotContainsString('applicant-files', $this->getJson('/api/v1/public/applicant/'.$token)->getContent());
    }

    public function test_bad_files_are_rejected(): void
    {
        $this->post($this->applyUrl(), $this->body() + [
            'resume' => UploadedFile::fake()->create('virus.exe', 10),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('resume');

        $this->post($this->applyUrl(), $this->body() + [
            'resume' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('resume');

        $this->assertSame(0, Applicant::query()->count());
    }

    public function test_required_questions_and_options_are_validated(): void
    {
        $this->postJson($this->applyUrl(), $this->body(['answers' => ['availability' => 'weekends']]))
            ->assertStatus(422)->assertJsonValidationErrors('answers.age_18');

        $this->postJson($this->applyUrl(), $this->body(['answers' => ['age_18' => 'maybe']]))
            ->assertStatus(422)->assertJsonValidationErrors(['answers.age_18', 'answers.availability']);

        $this->postJson($this->applyUrl(), $this->body(['answers' => ['availability' => 'never']]))
            ->assertStatus(422)->assertJsonValidationErrors('answers.availability');

        $this->assertSame(0, Applicant::query()->count());
    }

    public function test_every_question_type_is_validated(): void
    {
        $this->opening->workflow->firstStage()->update(['settings' => ['questions' => [
            ['key' => 'multi', 'label' => 'm', 'type' => 'multiselect', 'required' => true, 'options' => ['a', 'b'], 'help' => null],
            ['key' => 'num', 'label' => 'n', 'type' => 'number', 'required' => true, 'options' => [], 'help' => null],
            ['key' => 'when', 'label' => 'd', 'type' => 'date', 'required' => true, 'options' => [], 'help' => null],
            ['key' => 'mail', 'label' => 'e', 'type' => 'email', 'required' => true, 'options' => [], 'help' => null],
            ['key' => 'tel', 'label' => 'p', 'type' => 'phone', 'required' => true, 'options' => [], 'help' => null],
            ['key' => 'free', 'label' => 't', 'type' => 'textarea', 'required' => false, 'options' => [], 'help' => null],
        ]]]);

        $this->postJson($this->applyUrl(), $this->body(['answers' => [
            'multi' => ['a', 'z'], 'num' => 'abc', 'when' => '03/04/2026', 'mail' => 'nope', 'tel' => '12',
        ]]))->assertStatus(422)->assertJsonValidationErrors([
            'answers.multi.1', 'answers.num', 'answers.when', 'answers.mail', 'answers.tel',
        ]);

        $this->postJson($this->applyUrl(), $this->body(['answers' => [
            'multi' => ['a', 'b'], 'num' => '3.5', 'when' => '2026-03-04', 'mail' => 'a@b.co', 'tel' => '+1 555 123 4567', 'free' => 'hi', 'ignored' => 'x',
        ]]))->assertCreated();

        $answers = Applicant::query()->sole()->answers;
        $this->assertSame(['a', 'b'], $answers['multi']);
        $this->assertArrayNotHasKey('ignored', $answers);
    }

    public function test_contact_fields_are_validated(): void
    {
        $this->postJson($this->applyUrl(), $this->body(['email' => 'nope', 'phone' => '123']))
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'phone']);

        $this->postJson($this->applyUrl(), $this->body(['first_name' => str_repeat('a', 101)]))
            ->assertStatus(422)->assertJsonValidationErrors('first_name');
    }

    public function test_honeypot_returns_the_normal_shape_and_creates_nothing(): void
    {
        $response = $this->postJson($this->applyUrl(), $this->body(['website' => 'http://spam.example']))->assertCreated();

        $this->assertMatchesRegularExpression('#^https://portal\.test/applicant/[A-Za-z0-9]{40}$#', $response->json('data.portal_url'));
        $this->assertSame(0, Applicant::query()->count());
        $this->assertSame(0, HiringOutboxEvent::query()->count());
    }

    public function test_submitting_too_fast_or_without_started_at_is_422(): void
    {
        $this->postJson($this->applyUrl(), $this->body(['started_at' => (int) (microtime(true) * 1000) - 1000]))
            ->assertStatus(422)->assertJsonValidationErrors('started_at');

        $body = $this->body();
        unset($body['started_at']);
        $this->postJson($this->applyUrl(), $body)->assertStatus(422)->assertJsonValidationErrors('started_at');

        $this->assertSame(0, Applicant::query()->count());
    }

    public function test_the_same_email_cannot_apply_twice_while_active(): void
    {
        $this->postJson($this->applyUrl(), $this->body())->assertCreated();

        $this->postJson($this->applyUrl(), $this->body(['email' => 'SAM@Example.com']))
            ->assertStatus(409)
            ->assertExactJson(['message' => 'You already applied for this job. Check your email for your application link.']);

        $this->assertSame(1, Applicant::query()->count());

        // Not active any more (or on another opening): free to apply again.
        Applicant::query()->update(['status' => ApplicantStatus::Withdrawn->value]);
        $this->postJson($this->applyUrl(), $this->body())->assertCreated();
        $other = $this->makeOpening($this->opening->store, $this->opening->workflow);
        $this->postJson($this->applyUrl($other), $this->body())->assertCreated();
    }

    public function test_apply_is_throttled_per_ip(): void
    {
        config(['app.throttle_enforce' => true]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->applyUrl(), [])->assertStatus(422);
        }

        $this->postJson($this->applyUrl(), $this->body())->assertStatus(429);
    }
}
