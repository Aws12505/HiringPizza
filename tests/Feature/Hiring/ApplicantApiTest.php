<?php

namespace Tests\Feature\Hiring;

use App\Enums\BookingStatus;
use App\Enums\StageType;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\JobOpening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class ApplicantApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private const STORE = '03759-00001';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();
    }

    private function stage(HiringWorkflow $workflow, StageType $type): HiringWorkflowStage
    {
        return $workflow->stages()->where('type', $type->value)->firstOrFail();
    }

    private function url(string $path = ''): string
    {
        return '/api/v1/stores/'.self::STORE.'/applicants'.$path;
    }

    /**
     * @return array{0: HiringWorkflow, 1: JobOpening}
     */
    private function opening(string $store = self::STORE, string $title = 'Crew Member'): array
    {
        $workflow = HiringWorkflow::query()->first() ?? $this->makeWorkflow();

        return [$workflow, $this->makeOpening($this->makeStore($store), $workflow, ['title' => $title])];
    }

    public function test_index_rows_carry_the_card_fields(): void
    {
        [$workflow, $opening] = $this->opening();
        $screen = $this->stage($workflow, StageType::Review);
        $owner = User::query()->create(['id' => 21, 'name' => 'Omar Hale', 'email' => 'omar@example.com']);

        $applicant = $this->makeApplicant($opening, [
            'hiring_workflow_stage_id' => $screen->id,
            'owner_user_id' => $owner->id,
            'stage_entered_at' => now()->subDays(3)->subHour(),
        ]);

        $slot = InterviewSlot::query()->create([
            'store_id' => $opening->store_id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addMinutes(30),
        ]);
        $later = InterviewSlot::query()->create([
            'store_id' => $opening->store_id,
            'starts_at' => now()->addDays(5),
            'ends_at' => now()->addDays(5)->addMinutes(30),
        ]);
        InterviewBooking::query()->create(['interview_slot_id' => $later->id, 'applicant_id' => $applicant->id]);
        InterviewBooking::query()->create(['interview_slot_id' => $slot->id, 'applicant_id' => $applicant->id]);
        InterviewBooking::query()->create(['interview_slot_id' => $slot->id, 'applicant_id' => $applicant->id, 'status' => 'cancelled']);

        foreach (['sent', 'viewed', 'completed'] as $status) {
            ApplicantDocument::query()->create(['applicant_id' => $applicant->id, 'name' => 'Doc '.$status, 'body' => '<p>x</p>', 'fields' => [], 'status' => $status]);
        }

        $row = $this->getJson($this->url(), $this->headers())->assertOk()->json('data.0');

        $this->assertSame($applicant->id, $row['id']);
        $this->assertSame('Crew Member', $row['opening_title']);
        $this->assertSame(self::STORE, $row['store_number']);
        $this->assertSame('Screen', $row['stage_name']);
        $this->assertSame('review', $row['stage_type']);
        $this->assertSame('Omar Hale', $row['owner_name']);
        $this->assertSame(3, $row['days_in_stage']);
        $this->assertSame(2, $row['documents_pending_count']);
        $this->assertSame($slot->starts_at->toJSON(), $row['next_booking_at']);
        $this->assertArrayNotHasKey('portal_token', $row);
        $this->assertArrayNotHasKey('portal_token_hash', $row);
        $this->assertArrayNotHasKey('resume_path', $row);
    }

    public function test_index_filters_and_stage_counts(): void
    {
        [$workflow, $opening] = $this->opening();
        [, $second] = $this->opening(title: 'Driver');
        $this->makeStore('03759-00002');
        $elsewhere = $this->makeOpening($this->makeStore('03759-00002'), $workflow);

        $applied = $this->stage($workflow, StageType::Collect);
        $screen = $this->stage($workflow, StageType::Review);
        $owner = User::query()->create(['id' => 21, 'name' => 'Omar Hale', 'email' => 'omar@example.com']);

        $ava = $this->makeApplicant($opening, ['first_name' => 'Ava', 'last_name' => 'Rivera', 'email' => 'ava@example.com', 'phone' => '5550001111']);
        $ben = $this->makeApplicant($opening, ['first_name' => 'Ben', 'last_name' => 'Cole', 'email' => 'ben@example.com', 'hiring_workflow_stage_id' => $screen->id, 'owner_user_id' => $owner->id]);
        $cat = $this->makeApplicant($second, ['first_name' => 'Cat', 'last_name' => 'Doe', 'hiring_workflow_stage_id' => $screen->id]);
        $gone = $this->makeApplicant($opening, ['first_name' => 'Gus', 'status' => 'rejected']);
        $this->makeApplicant($elsewhere, ['first_name' => 'Zed']);

        // Default: active applicants of this store only.
        $all = $this->getJson($this->url(), $this->headers())->assertOk();
        $this->assertSame(3, $all->json('total'));
        $this->assertEquals([$applied->id => 1, $screen->id => 2], $all->json('stage_counts'));

        // Stage filter narrows the rows but not the counts.
        $byStage = $this->getJson($this->url('?stage_id='.$screen->id), $this->headers())->assertOk();
        $this->assertEqualsCanonicalizing([$ben->id, $cat->id], collect($byStage->json('data'))->pluck('id')->all());
        $this->assertEquals([$applied->id => 1, $screen->id => 2], $byStage->json('stage_counts'));

        // Other filters narrow the counts too.
        $byOpening = $this->getJson($this->url('?job_opening_id='.$opening->id.'&stage_id='.$screen->id), $this->headers())->assertOk();
        $this->assertSame([$ben->id], collect($byOpening->json('data'))->pluck('id')->all());
        $this->assertEquals([$applied->id => 1, $screen->id => 1], $byOpening->json('stage_counts'));

        $this->assertSame([$gone->id], collect($this->getJson($this->url('?status=rejected'), $this->headers())->json('data'))->pluck('id')->all());
        $this->assertSame(4, $this->getJson($this->url('?status=all'), $this->headers())->json('total'));
        $this->assertSame([$ben->id], collect($this->getJson($this->url('?owner_user_id=21'), $this->headers())->json('data'))->pluck('id')->all());

        // q matches name, email and phone; several words must all match.
        foreach (['riv', 'ava@exam', '5550001', 'ava riv'] as $q) {
            $this->assertSame([$ava->id], collect($this->getJson($this->url('?q='.urlencode($q)), $this->headers())->json('data'))->pluck('id')->all(), $q);
        }
        $this->assertSame(0, $this->getJson($this->url('?q=ava+cole'), $this->headers())->json('total'));

        // Empty result still has an object for stage_counts.
        $empty = $this->getJson($this->url('?q=nobody'), $this->headers())->assertOk();
        $this->assertSame([], $empty->json('data'));
        $this->assertSame('{}', json_encode($empty->json('stage_counts') ?: new \stdClass));
    }

    public function test_index_sorts_newest_first_by_default_and_by_stage_entry(): void
    {
        [, $opening] = $this->opening();

        $old = $this->makeApplicant($opening, ['first_name' => 'Old', 'created_at' => now()->subDays(5), 'stage_entered_at' => now()->subHour()]);
        $new = $this->makeApplicant($opening, ['first_name' => 'New', 'created_at' => now()->subDay(), 'stage_entered_at' => now()->subDays(9)]);

        $ids = fn (string $query) => collect($this->getJson($this->url($query), $this->headers())->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$new->id, $old->id], $ids(''));
        $this->assertSame([$old->id, $new->id], $ids('?sort=stage_entered_at'));
        $this->assertSame([$new->id, $old->id], $ids('?sort=stage_entered_at&sort_dir=asc'));
        $this->assertSame(1, count($this->getJson($this->url('?per_page=1'), $this->headers())->json('data')));
    }

    public function test_index_global_filters_by_store_numbers(): void
    {
        [$workflow, $opening] = $this->opening();
        $two = $this->makeOpening($this->makeStore('03759-00002'), $workflow);
        $three = $this->makeOpening($this->makeStore('03759-00003'), $workflow);

        $a = $this->makeApplicant($opening);
        $b = $this->makeApplicant($two);
        $c = $this->makeApplicant($three);

        $response = $this->getJson('/api/v1/applicants?storeIds[]='.self::STORE.'&storeIds[]=03759-00003', $this->headers())->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $c->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([self::STORE, '03759-00003'], collect($response->json('data'))->pluck('store_number')->all());
        $this->assertArrayHasKey('stage_counts', $response->json());

        $this->assertSame(3, $this->getJson('/api/v1/applicants', $this->headers())->json('total'));
        $this->getJson('/api/v1/applicants?storeIds[]=nope', $this->headers())->assertNotFound();
        $this->assertNotNull($b);
    }

    public function test_show_returns_the_full_applicant_without_document_values(): void
    {
        [$workflow, $opening] = $this->opening();
        $owner = User::query()->create(['id' => 21, 'name' => 'Omar Hale', 'email' => 'omar@example.com']);
        $applicant = $this->makeApplicant($opening, [
            'answers' => ['age_18' => 'yes'],
            'owner_user_id' => $owner->id,
            'resume_path' => 'resumes/ava.pdf',
            'resume_name' => 'ava.pdf',
        ]);

        $slot = InterviewSlot::query()->create(['store_id' => $opening->store_id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'location' => 'Back room']);
        InterviewBooking::query()->create(['interview_slot_id' => $slot->id, 'applicant_id' => $applicant->id]);

        ApplicantDocument::query()->create([
            'applicant_id' => $applicant->id, 'name' => 'W-4', 'body' => '<p>[[field:ssn]]</p>',
            'fields' => [['key' => 'ssn', 'label' => 'SSN', 'type' => 'ssn', 'required' => true, 'prefill' => null]],
            'values' => ['ssn' => '123-45-6789'], 'status' => 'completed', 'pdf_path' => 'documents/w4.pdf',
        ]);

        // Older and newer events: newest comes first.
        $this->postJson($this->url('/'.$applicant->id.'/notes'), ['body' => 'first'], $this->headers())->assertCreated();
        $this->travel(1)->minutes();
        $this->postJson($this->url('/'.$applicant->id.'/notes'), ['body' => 'second'], $this->headers())->assertCreated();

        $response = $this->getJson($this->url('/'.$applicant->id), $this->headers())->assertOk();
        $data = $response->json('data');

        $this->assertSame('Ava', $data['first_name']);
        $this->assertSame(['age_18' => 'yes'], $data['answers']);
        $this->assertSame('Crew Member', $data['opening']['title']);
        $this->assertSame(self::STORE, $data['opening']['store_number']);
        $this->assertSame('Applied', $data['stage']['name']);
        $this->assertCount(6, $data['stages']);
        $this->assertSame('age_18', $data['stages'][0]['settings']['questions'][0]['key']);
        $this->assertSame(['id' => 21, 'name' => 'Omar Hale'], $data['owner']);
        $this->assertTrue($data['has_resume']);
        $this->assertSame('ava.pdf', $data['resume_name']);

        $this->assertSame(['second', 'first'], collect($data['events'])->pluck('data.body')->all());
        $this->assertSame('Dana Whitfield', $data['events'][0]['user_name']);

        $this->assertSame('Back room', $data['bookings'][0]['slot']['location']);

        $this->assertCount(1, $data['documents']);
        $document = $data['documents'][0];
        $this->assertSame('completed', $document['status']);
        $this->assertTrue($document['has_pdf']);
        $this->assertSame('ssn', $document['fields'][0]['key']);
        $this->assertArrayNotHasKey('values', $document);
        $this->assertArrayNotHasKey('pdf_path', $document);
        $this->assertStringNotContainsString('123-45-6789', $response->getContent());
        foreach (['portal_token', 'portal_token_hash', 'resume_path'] as $secret) {
            $this->assertArrayNotHasKey($secret, $data);
        }
    }

    public function test_move_changes_stage_and_writes_timeline_and_outbox(): void
    {
        [$workflow, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $screen = $this->stage($workflow, StageType::Review);

        $response = $this->postJson($this->url('/'.$applicant->id.'/move'), ['stage_id' => $screen->id], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.hiring_workflow_stage_id', $screen->id)
            ->assertJsonPath('data.stage.name', 'Screen')
            ->assertJsonPath('data.events.0.type', 'stage_changed')
            ->assertJsonPath('data.events.0.data.to_stage', 'Screen')
            ->assertJsonPath('data.events.0.user_id', 9);

        $this->assertSame($screen->id, $applicant->fresh()->hiring_workflow_stage_id);
        $this->assertSame('user', $applicant->events()->where('type', 'stage_changed')->sole()->actor);

        $outbox = HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.stage_changed')->sole();
        $this->assertSame($applicant->id, $outbox->payload['data']['applicant_id']);
        $this->assertSame($screen->id, $outbox->payload['data']['to_stage_id']);
        Queue::assertPushed(PublishOutboxEventJob::class);

        // Moving to the stage it is already in changes nothing.
        $this->postJson($this->url('/'.$applicant->id.'/move'), ['stage_id' => $screen->id], $this->headers())->assertOk();
        $this->assertSame(1, $applicant->events()->where('type', 'stage_changed')->count());
        $this->assertNotNull($response);
    }

    public function test_move_validation(): void
    {
        [$workflow, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $foreign = HiringWorkflow::query()->create(['name' => 'Other'])->stages()->create(['position' => 1, 'name' => 'Solo', 'type' => 'collect']);

        $this->postJson($this->url('/'.$applicant->id.'/move'), [], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stage_id']);

        // A stage of another workflow.
        $this->postJson($this->url('/'.$applicant->id.'/move'), ['stage_id' => $foreign->id], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stage_id']);

        // Hired goes through hire.
        $this->postJson($this->url('/'.$applicant->id.'/move'), ['stage_id' => $this->stage($workflow, StageType::Hired)->id], $this->headers())
            ->assertUnprocessable()->assertJsonPath('errors.stage_id.0', 'Use hire to move an applicant to the hired stage.');

        // Rejected goes through reject, which asks for a reason.
        $this->postJson($this->url('/'.$applicant->id.'/move'), ['stage_id' => $this->stage($workflow, StageType::Rejected)->id], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stage_id']);

        $this->assertSame($this->stage($workflow, StageType::Collect)->id, $applicant->fresh()->hiring_workflow_stage_id);
        $this->assertSame(0, HiringOutboxEvent::query()->count());

        // Hired and withdrawn applicants stay where they are.
        foreach (['hired', 'withdrawn'] as $status) {
            $done = $this->makeApplicant($opening, ['status' => $status]);
            $this->postJson($this->url('/'.$done->id.'/move'), ['stage_id' => $this->stage($workflow, StageType::Review)->id], $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors(['stage_id']);
        }
    }

    public function test_reject_requires_a_reason_and_moves_to_the_rejected_stage(): void
    {
        [$workflow, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $url = $this->url('/'.$applicant->id.'/reject');

        $this->postJson($url, [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson($url, ['reason' => ''], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->postJson($url, ['reason' => 'No availability'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejected_reason', 'No availability')
            ->assertJsonPath('data.stage.type', 'rejected');

        $fresh = $applicant->fresh();
        $this->assertSame($this->stage($workflow, StageType::Rejected)->id, $fresh->hiring_workflow_stage_id);
        $this->assertSame(['stage_changed', 'rejected'], $fresh->events()->orderBy('id')->pluck('type')->all());
        $this->assertSame(1, HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.stage_changed')->count());

        // Already rejected.
        $this->postJson($url, ['reason' => 'Again'], $this->headers())->assertUnprocessable();
    }

    public function test_reject_cancels_future_interview_bookings_and_keeps_past_ones(): void
    {
        [, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $book = function (string $when) use ($opening, $applicant): InterviewBooking {
            $slot = InterviewSlot::query()->create(['store_id' => $opening->store_id, 'starts_at' => now()->modify($when), 'ends_at' => now()->modify($when)->addHour()]);

            return InterviewBooking::query()->create(['interview_slot_id' => $slot->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);
        };
        $future = $book('+2 days');
        $past = $book('-2 days');
        $attended = $book('+3 days');
        $attended->update(['status' => BookingStatus::Attended]);

        $this->postJson($this->url('/'.$applicant->id.'/reject'), ['reason' => 'No availability'], $this->headers())->assertOk();

        $this->assertSame(BookingStatus::Cancelled, $future->fresh()->status);
        $this->assertSame(BookingStatus::Booked, $past->fresh()->status);
        $this->assertSame(BookingStatus::Attended, $attended->fresh()->status);

        $cancelled = $applicant->events()->where('type', 'interview_cancelled')->sole();
        $this->assertSame('rejected', $cancelled->data['reason']);
        $this->assertSame($future->id, $cancelled->data['booking_id']);
        $this->assertSame('user', $cancelled->actor);
    }

    public function test_file_answers_come_back_as_their_name_only(): void
    {
        [, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening, ['answers' => [
            'age_18' => 'yes',
            'permit' => ['path' => 'applicant-files/1/secret-path.pdf', 'name' => 'Work permit.pdf'],
        ]]);

        $show = $this->getJson($this->url('/'.$applicant->id), $this->headers())->assertOk();
        $this->assertSame(['age_18' => 'yes', 'permit' => ['name' => 'Work permit.pdf']], $show->json('data.answers'));
        $this->assertStringNotContainsString('secret-path', $show->getContent());

        $index = $this->getJson($this->url(), $this->headers())->assertOk();
        $this->assertSame(['name' => 'Work permit.pdf'], $index->json('data.0.answers.permit'));
        $this->assertStringNotContainsString('secret-path', $index->getContent());
    }

    public function test_note_is_recorded_on_the_timeline(): void
    {
        [, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $url = $this->url('/'.$applicant->id.'/notes');

        $this->postJson($url, [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson($url, ['body' => str_repeat('a', 5001)], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['body']);

        $this->postJson($url, ['body' => 'Called, left voicemail'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.type', 'note')
            ->assertJsonPath('data.actor', 'user')
            ->assertJsonPath('data.user_name', 'Dana Whitfield')
            ->assertJsonPath('data.data.body', 'Called, left voicemail');

        $event = $applicant->events()->sole();
        $this->assertSame('note', $event->type);
        $this->assertSame(9, $event->user_id);
        $this->assertNotNull($applicant->fresh()->last_activity_at);
    }

    public function test_owner_can_be_set_and_cleared(): void
    {
        [, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $omar = User::query()->create(['id' => 21, 'name' => 'Omar Hale', 'email' => 'omar@example.com']);
        $url = $this->url('/'.$applicant->id.'/owner');

        $this->postJson($url, [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
        $this->postJson($url, ['user_id' => 999], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

        $this->postJson($url, ['user_id' => $omar->id], $this->headers())
            ->assertOk()->assertJsonPath('data.owner.name', 'Omar Hale')->assertJsonPath('data.owner_user_id', 21);
        $this->assertSame(21, $applicant->fresh()->owner_user_id);

        $event = $applicant->events()->where('type', 'owner_changed')->sole();
        $this->assertSame(['from_user_id' => null, 'from_name' => null, 'to_user_id' => 21, 'to_name' => 'Omar Hale'], $event->data + ['from_user_id' => null, 'from_name' => null]);

        $this->postJson($url, ['user_id' => null], $this->headers())
            ->assertOk()->assertJsonPath('data.owner', null);
        $this->assertNull($applicant->fresh()->owner_user_id);
        $this->assertSame(2, $applicant->events()->where('type', 'owner_changed')->count());

        // Clearing an empty owner is a no-op.
        $this->postJson($url, ['user_id' => null], $this->headers())->assertOk();
        $this->assertSame(2, $applicant->events()->where('type', 'owner_changed')->count());
    }

    public function test_resume_downloads_from_the_private_disk(): void
    {
        Storage::fake('local');
        [, $opening] = $this->opening();
        $withResume = $this->makeApplicant($opening, ['resume_path' => 'resumes/ava.pdf', 'resume_name' => 'Ava CV.pdf']);
        $without = $this->makeApplicant($opening);
        $missingFile = $this->makeApplicant($opening, ['resume_path' => 'resumes/gone.pdf', 'resume_name' => 'gone.pdf']);
        Storage::disk('local')->put('resumes/ava.pdf', 'PDF-BYTES');

        $response = $this->get($this->url('/'.$withResume->id.'/resume'), $this->headers());
        $response->assertOk()->assertDownload('Ava CV.pdf');
        $this->assertSame('PDF-BYTES', $response->streamedContent());

        $this->getJson($this->url('/'.$without->id.'/resume'), $this->headers())->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->getJson($this->url('/'.$missingFile->id.'/resume'), $this->headers())->assertNotFound();
    }

    public function test_answer_files_download_from_the_applicant_folder_only(): void
    {
        Storage::fake('local');
        [, $opening] = $this->opening();
        $applicant = $this->makeApplicant($opening);
        $applicant->forceFill(['answers' => [
            'permit' => ['path' => 'applicant-files/'.$applicant->id.'/permit.pdf', 'name' => 'Work permit.pdf'],
            'sneaky' => ['path' => 'resumes/other.pdf', 'name' => 'other.pdf'],
            'age_18' => 'yes',
        ]])->save();
        Storage::disk('local')->put('applicant-files/'.$applicant->id.'/permit.pdf', 'PERMIT');
        Storage::disk('local')->put('resumes/other.pdf', 'OTHER');

        $response = $this->get($this->url('/'.$applicant->id.'/answers/permit/file'), $this->headers());
        $response->assertOk()->assertDownload('Work permit.pdf');
        $this->assertSame('PERMIT', $response->streamedContent());

        $this->getJson($this->url('/'.$applicant->id.'/answers/sneaky/file'), $this->headers())->assertNotFound();
        $this->getJson($this->url('/'.$applicant->id.'/answers/age_18/file'), $this->headers())->assertNotFound();
        $this->getJson($this->url('/'.$applicant->id.'/answers/missing/file'), $this->headers())->assertNotFound();
    }

    public function test_an_applicant_of_another_store_is_not_found(): void
    {
        Storage::fake('local');
        $this->makeStore(self::STORE);
        [$workflow, $opening] = $this->opening('03759-00002');
        $applicant = $this->makeApplicant($opening, ['resume_path' => 'resumes/x.pdf', 'resume_name' => 'x.pdf']);
        Storage::disk('local')->put('resumes/x.pdf', 'x');
        $stage = $this->stage($workflow, StageType::Review);
        $base = $this->url('/'.$applicant->id);
        $missing = ['message' => 'Not found'];

        $this->getJson($base, $this->headers())->assertNotFound()->assertExactJson($missing);
        $this->postJson($base.'/move', ['stage_id' => $stage->id], $this->headers())->assertNotFound()->assertExactJson($missing);
        $this->postJson($base.'/reject', ['reason' => 'x'], $this->headers())->assertNotFound()->assertExactJson($missing);
        $this->postJson($base.'/notes', ['body' => 'x'], $this->headers())->assertNotFound()->assertExactJson($missing);
        $this->postJson($base.'/owner', ['user_id' => null], $this->headers())->assertNotFound()->assertExactJson($missing);
        $this->getJson($base.'/resume', $this->headers())->assertNotFound()->assertExactJson($missing);

        $this->assertSame(0, Applicant::query()->find($applicant->id)->events()->count());
    }
}
