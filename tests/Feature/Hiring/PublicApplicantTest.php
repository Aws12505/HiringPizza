<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Enums\DocumentStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantEvent;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\JobOpening;
use App\Services\Hiring\ApplicantPipelineService;
use App\Services\Hiring\ApplicantTimeline;
use App\Services\Hiring\AutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class PublicApplicantTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private HiringWorkflow $workflow;

    private JobOpening $opening;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);

        $this->workflow = $this->makeWorkflow();
        $this->opening = $this->makeOpening($this->makeStore(), $this->workflow, [
            'title' => 'Crew Member',
            'location_label' => 'Downtown',
        ]);
    }

    private function stage(StageType $type)
    {
        return $this->workflow->stages()->where('type', $type->value)->firstOrFail();
    }

    private function applicantAt(StageType $type, array $attributes = []): Applicant
    {
        return $this->makeApplicant($this->opening, ['hiring_workflow_stage_id' => $this->stage($type)->id] + $attributes);
    }

    private function url(Applicant $applicant, string $suffix = ''): string
    {
        return '/api/v1/public/applicant/'.$applicant->portal_token.$suffix;
    }

    private function nextStep(Applicant $applicant): string
    {
        return $this->getJson($this->url($applicant))->assertOk()->json('data.next_step');
    }

    private function slot(string $when = '+2 days'): InterviewSlot
    {
        return InterviewSlot::query()->create([
            'store_id' => $this->opening->store_id,
            'starts_at' => now()->modify($when),
            'ends_at' => now()->modify($when)->addMinutes(30),
            'location' => 'Back office',
            'capacity' => 1,
        ]);
    }

    public function test_unknown_token_is_404(): void
    {
        $this->getJson('/api/v1/public/applicant/nope')->assertNotFound();
        $this->postJson('/api/v1/public/applicant/nope/answers', [])->assertNotFound();
        $this->postJson('/api/v1/public/applicant/nope/withdraw')->assertNotFound();
    }

    public function test_payload_shape_and_nothing_internal_leaks(): void
    {
        $applicant = $this->makeApplicant($this->opening, [
            'answers' => ['age_18' => 'yes'],
            'phone' => '5559990000',
            'email' => 'secret@example.com',
            'rejected_reason' => 'internal',
        ]);

        $response = $this->getJson($this->url($applicant))->assertOk();

        $this->assertSame(
            ['first_name', 'opening', 'status', 'stage', 'next_step', 'bookings', 'documents', 'can_withdraw'],
            array_keys($response->json('data')),
        );
        $response->assertJsonPath('data.first_name', 'Ava')
            ->assertJsonPath('data.opening', ['title' => 'Crew Member', 'store_number' => '03759-00001', 'location_label' => 'Downtown'])
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.stage', ['name' => 'Applied', 'type' => 'collect'])
            ->assertJsonPath('data.can_withdraw', true);

        $body = $response->getContent();
        foreach (['secret@example.com', '5559990000', 'internal', $applicant->portal_token, 'owner', 'events'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_next_step_for_every_stage_type_and_status(): void
    {
        // Collect: first stage with no answers asks, with answers waits.
        $fresh = $this->makeApplicant($this->opening);
        $response = $this->getJson($this->url($fresh))->assertOk();
        $this->assertSame('answer_questions', $response->json('data.next_step'));
        $this->assertSame(['age_18', 'availability', 'worked_pizza'], array_column($response->json('data.questions'), 'key'));
        $this->assertSame([], $response->json('data.answers'));

        $answered = $this->makeApplicant($this->opening, ['answers' => ['age_18' => 'yes']]);
        $response = $this->getJson($this->url($answered))->assertOk();
        $this->assertSame('waiting', $response->json('data.next_step'));
        $this->assertArrayNotHasKey('questions', $response->json('data'));
        $this->assertArrayNotHasKey('answers', $response->json('data'));

        // Review waits.
        $this->assertSame('waiting', $this->nextStep($this->applicantAt(StageType::Review)));

        // Interview: book until a future booked slot exists.
        $interview = $this->applicantAt(StageType::Interview);
        $this->assertSame('book_interview', $this->nextStep($interview));

        $past = InterviewBooking::query()->create(['interview_slot_id' => $this->slot('-2 days')->id, 'applicant_id' => $interview->id]);
        InterviewBooking::query()->create(['interview_slot_id' => $this->slot()->id, 'applicant_id' => $interview->id, 'status' => BookingStatus::Cancelled]);
        $this->assertSame('book_interview', $this->nextStep($interview));

        $booked = InterviewBooking::query()->create(['interview_slot_id' => $this->slot('+3 days')->id, 'applicant_id' => $interview->id]);
        $response = $this->getJson($this->url($interview))->assertOk();
        $this->assertSame('interview_booked', $response->json('data.next_step'));

        // Cancelled bookings are hidden, the rest newest first.
        $this->assertSame([$booked->id, $past->id], array_column($response->json('data.bookings'), 'id'));
        $this->assertSame(['id', 'status', 'starts_at', 'ends_at', 'location'], array_keys($response->json('data.bookings.0')));
        $this->assertSame('Back office', $response->json('data.bookings.0.location'));

        // Documents: sign until every one is completed.
        $paperwork = $this->applicantAt(StageType::Documents);
        $this->assertSame('waiting', $this->nextStep($paperwork));

        $document = ApplicantDocument::query()->create([
            'applicant_id' => $paperwork->id, 'name' => 'W-4', 'body' => '<p>x</p>', 'fields' => [], 'status' => DocumentStatus::Sent,
        ]);
        $response = $this->getJson($this->url($paperwork))->assertOk();
        $this->assertSame('sign_documents', $response->json('data.next_step'));
        $this->assertSame([['id' => $document->id, 'name' => 'W-4', 'status' => 'sent', 'completed_at' => null]], $response->json('data.documents'));

        $document->update(['status' => DocumentStatus::Completed, 'completed_at' => now()]);
        $this->assertSame('waiting', $this->nextStep($paperwork));

        // Final statuses beat the stage.
        $this->assertSame('hired', $this->nextStep($this->applicantAt(StageType::Hired, ['status' => ApplicantStatus::Hired])));
        $this->assertSame('closed', $this->nextStep($this->applicantAt(StageType::Rejected, ['status' => ApplicantStatus::Rejected])));
        $withdrawn = $this->applicantAt(StageType::Collect, ['status' => ApplicantStatus::Withdrawn]);
        $response = $this->getJson($this->url($withdrawn))->assertOk();
        $this->assertSame('withdrawn', $response->json('data.next_step'));
        $this->assertFalse($response->json('data.can_withdraw'));
    }

    public function test_answers_are_accepted_only_when_questions_are_open(): void
    {
        $this->mock(AutomationEngine::class)->shouldReceive('fire')->never();

        $waiting = $this->applicantAt(StageType::Review);
        $this->postJson($this->url($waiting, '/answers'), ['answers' => ['age_18' => 'yes']])->assertStatus(409);

        $answered = $this->makeApplicant($this->opening, ['answers' => ['age_18' => 'yes']]);
        $this->postJson($this->url($answered, '/answers'), ['answers' => ['age_18' => 'no']])->assertStatus(409);
        $this->assertSame(['age_18' => 'yes'], $answered->fresh()->answers);
    }

    public function test_answers_for_the_first_stage_are_validated_merged_and_fire_the_trigger(): void
    {
        $applicant = $this->makeApplicant($this->opening);

        $this->postJson($this->url($applicant, '/answers'), ['answers' => ['age_18' => 'maybe']])
            ->assertStatus(422)->assertJsonValidationErrors(['answers.age_18', 'answers.availability']);

        $engine = $this->mock(AutomationEngine::class);
        $engine->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'answers_submitted');

        $response = $this->postJson($this->url($applicant, '/answers'), ['answers' => ['age_18' => 'yes', 'availability' => 'open']])->assertOk();

        $this->assertSame('waiting', $response->json('data.next_step'));
        $this->assertSame(['age_18' => 'yes', 'availability' => 'open'], $applicant->fresh()->answers);

        $event = $applicant->events()->sole();
        $this->assertSame('answers_submitted', $event->type);
        $this->assertSame('applicant', $event->actor);
    }

    public function test_a_later_collect_stage_takes_answers_once(): void
    {
        $screen = $this->stage(StageType::Review);
        $screen->update(['type' => StageType::Collect, 'settings' => ['questions' => [
            ['key' => 'start', 'label' => 'Start date', 'type' => 'date', 'required' => true, 'options' => [], 'help' => null],
            ['key' => 'id_scan', 'label' => 'ID', 'type' => 'file', 'required' => false, 'options' => [], 'help' => null],
        ]]]);

        $applicant = $this->makeApplicant($this->opening, [
            'hiring_workflow_stage_id' => $screen->id,
            'answers' => ['age_18' => 'yes'],
            'stage_entered_at' => now()->subMinute(),
        ]);

        $response = $this->getJson($this->url($applicant))->assertOk();
        $this->assertSame('answer_questions', $response->json('data.next_step'));
        $this->assertSame(['start', 'id_scan'], array_column($response->json('data.questions'), 'key'));
        $this->assertSame(['age_18' => 'yes'], $response->json('data.answers'));

        $this->mock(AutomationEngine::class)->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'answers_submitted');

        $response = $this->post($this->url($applicant, '/answers'), [
            'answers' => ['start' => '2026-12-20'],
            'answers_files' => ['id_scan' => UploadedFile::fake()->create('id.jpg', 20, 'image/jpeg')],
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('waiting', $response->json('data.next_step'));
        $answers = $applicant->fresh()->answers;
        $this->assertSame('yes', $answers['age_18']);
        $this->assertSame('2026-12-20', $answers['start']);
        Storage::disk('local')->assertExists($answers['id_scan']['path']);

        $this->postJson($this->url($applicant, '/answers'), ['answers' => ['start' => '2026-12-21']])->assertStatus(409);
    }

    public function test_a_collect_stage_entered_in_the_same_second_is_not_already_answered(): void
    {
        $this->freezeTime();
        $this->mock(AutomationEngine::class)->shouldReceive('fire');

        $second = $this->stage(StageType::Review);
        $second->update(['type' => StageType::Collect, 'settings' => ['questions' => [
            ['key' => 'start', 'label' => 'Start date', 'type' => 'date', 'required' => true, 'options' => [], 'help' => null],
        ]]]);

        // Answered the first stage, then an automation moved the applicant on at once.
        $applicant = $this->makeApplicant($this->opening, ['answers' => ['age_18' => 'yes']]);
        ApplicantTimeline::record($applicant, 'answers_submitted', ['stage_id' => $applicant->hiring_workflow_stage_id], 'applicant');
        app(ApplicantPipelineService::class)->moveTo($applicant, $second, 'system');

        $this->assertSame('answer_questions', $this->nextStep($applicant));

        $this->postJson($this->url($applicant, '/answers'), ['answers' => ['start' => '2026-12-20']])->assertOk();
        $this->assertSame('waiting', $this->nextStep($applicant));
    }

    public function test_portal_answers_fire_the_trigger_only_on_the_stage_they_were_given_on(): void
    {
        $applicant = $this->makeApplicant($this->opening);
        $screen = $this->stage(StageType::Review);

        // The applicant is moved on while their answers are being saved.
        ApplicantEvent::created(function (ApplicantEvent $event) use ($screen) {
            if ($event->type === 'answers_submitted') {
                Applicant::query()->whereKey($event->applicant_id)->update(['hiring_workflow_stage_id' => $screen->id]);
            }
        });
        $this->mock(AutomationEngine::class)->shouldReceive('fire')->never();

        $this->postJson($this->url($applicant, '/answers'), ['answers' => ['age_18' => 'yes', 'availability' => 'open']])->assertOk();

        $this->assertSame(['age_18' => 'yes', 'availability' => 'open'], $applicant->fresh()->answers);
    }

    public function test_portal_answers_take_files_only_for_file_questions(): void
    {
        $applicant = $this->makeApplicant($this->opening);

        $this->post($this->url($applicant, '/answers'), [
            'answers' => ['age_18' => 'no', 'availability' => 'open'],
            'answers_files' => ['age_18' => UploadedFile::fake()->create('yes.png', 10, 'image/png')],
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('answers_files');

        $this->assertSame([], $applicant->fresh()->answers);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_withdraw_cancels_future_interview_bookings_and_keeps_past_ones(): void
    {
        $applicant = $this->applicantAt(StageType::Interview);
        $future = InterviewBooking::query()->create(['interview_slot_id' => $this->slot('+2 days')->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);
        $past = InterviewBooking::query()->create(['interview_slot_id' => $this->slot('-2 days')->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);

        $this->postJson($this->url($applicant, '/withdraw'))->assertOk();

        $this->assertSame(BookingStatus::Cancelled, $future->fresh()->status);
        $this->assertSame(BookingStatus::Booked, $past->fresh()->status);

        $cancelled = $applicant->events()->where('type', 'interview_cancelled')->sole();
        $this->assertSame('withdrawn', $cancelled->data['reason']);
        $this->assertSame($future->id, $cancelled->data['booking_id']);
        $this->assertSame('applicant', $cancelled->actor);
    }

    public function test_withdraw_marks_the_applicant_and_notifies_staff(): void
    {
        $applicant = $this->applicantAt(StageType::Review);

        $response = $this->postJson($this->url($applicant, '/withdraw'))->assertOk();

        $this->assertSame('withdrawn', $response->json('data.status'));
        $this->assertSame('withdrawn', $response->json('data.next_step'));
        $this->assertFalse($response->json('data.can_withdraw'));

        $fresh = $applicant->fresh();
        $this->assertSame(ApplicantStatus::Withdrawn, $fresh->status);
        $this->assertNotNull($fresh->withdrawn_at);
        $this->assertSame($this->stage(StageType::Review)->id, $fresh->hiring_workflow_stage_id);

        $event = $applicant->events()->sole();
        $this->assertSame('withdrawn', $event->type);
        $this->assertSame('applicant', $event->actor);

        $notification = HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->sole()->payload['data'];
        $this->assertSame('applicant_withdrew', $notification['payload']['type']);
        $this->assertSame(['03759-00001'], $notification['stores']);
        $this->assertSame("/operations/recruiting?applicant={$applicant->id}", $notification['payload']['action_url']);
    }

    public function test_withdraw_only_works_while_active(): void
    {
        foreach ([ApplicantStatus::Withdrawn, ApplicantStatus::Rejected, ApplicantStatus::Hired] as $status) {
            $applicant = $this->makeApplicant($this->opening, ['status' => $status]);

            $this->postJson($this->url($applicant, '/withdraw'))->assertStatus(409);
            $this->assertSame($status, $applicant->fresh()->status);
        }

        $this->assertSame(0, HiringOutboxEvent::query()->count());
    }
}
