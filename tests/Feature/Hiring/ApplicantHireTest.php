<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Enums\StageType;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\ApplicantEvent;
use App\Models\AuditLog;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Services\Hiring\ApplicantDocumentService;
use App\Services\Hiring\ApplicantHireService;
use App\Services\Hiring\AutomationEngine;
use App\Services\Hiring\DocumentSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class ApplicantHireTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private HiringWorkflow $workflow;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config([
            'nats.dev_mode' => false,
            'services.lc_portal.url' => 'https://portal.test',
            // The TCP push is skipped when writes are off.
            'tcp.driver' => 'fake',
            'tcp.writes_enabled' => false,
        ]);
        $this->fakeAuthServer();
        $this->mock(AutomationEngine::class)->shouldReceive('fire');

        $this->workflow = $this->makeWorkflow();
        $this->applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->workflow), [
            'hiring_workflow_stage_id' => $this->workflow->stages()->where('type', StageType::Documents->value)->firstOrFail()->id,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ava',
            'last_name' => 'Rivera',
            'gender' => 'female',
            'employment_type' => 'W2',
            'status_history' => [['status' => 'hired', 'effective_date' => '2026-12-07']],
            'pay_history' => [['base_pay' => 15.5, 'performance_pay' => 0, 'effective_date' => '2026-12-07']],
            'contacts' => [['contact_name' => 'Work', 'contact_type' => 'email', 'contact_value' => 'ava@example.com', 'is_primary' => true]],
        ], $overrides);
    }

    private function url(?Applicant $applicant = null): string
    {
        return '/api/v1/stores/03759-00001/applicants/'.($applicant ?? $this->applicant)->id.'/hire';
    }

    private function signSsnDocument(string $ssn = '123-45-6789'): void
    {
        $template = DocumentTemplate::query()->create([
            'name' => 'Payroll',
            'body' => '<p>[[field:ssn]]</p>',
            'fields' => [['key' => 'ssn', 'label' => 'SSN', 'type' => 'ssn', 'required' => true, 'prefill' => null]],
        ]);
        $document = app(ApplicantDocumentService::class)->send($this->applicant, [$template->id])->sole();
        app(DocumentSigningService::class)->complete($document, ['ssn' => $ssn], [], '127.0.0.1', 'PHPUnit');
    }

    public function test_hire_creates_the_employee_with_the_ssn_from_the_document(): void
    {
        $this->signSsnDocument();

        $response = $this->postJson($this->url(), $this->payload(), $this->headers())->assertCreated();

        $employee = Employee::query()->sole();
        $response->assertExactJson(['data' => [
            'applicant_id' => $this->applicant->id,
            'employee_id' => $employee->id,
            'stage' => [
                'id' => $this->workflow->hiredStage()->id,
                'name' => 'Hired',
                'type' => 'hired',
            ],
        ]]);
        $this->assertStringNotContainsString('123-45-6789', $response->getContent());
        $this->assertStringNotContainsString('6789', $response->getContent());

        $this->assertSame('123-45-6789', $employee->ssn);
        $this->assertSame('Ava', $employee->first_name);
        $this->assertSame('03759-00001', $employee->stores()->first()->store->store_number);

        $applicant = $this->applicant->fresh();
        $this->assertSame($employee->id, $applicant->employee_id);
        $this->assertSame(ApplicantStatus::Hired, $applicant->status);
        $this->assertSame($this->workflow->hiredStage()->id, $applicant->hiring_workflow_stage_id);
        $this->assertNotNull($applicant->hired_at);

        $hired = ApplicantEvent::query()->where('type', 'hired')->sole();
        $this->assertSame($employee->id, $hired->data['employee_id']);
        $this->assertSame(9, $hired->user_id);
        $this->assertSame(1, ApplicantEvent::query()->where('type', 'stage_changed')->count());

        $outbox = HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.hired')->sole();
        $this->assertSame([
            'applicant_id' => $this->applicant->id,
            'employee_id' => $employee->id,
            'store_number' => '03759-00001',
        ], $outbox->payload['data']);
        $this->assertSame(1, HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.stage_changed')->count());
        $this->assertSame(1, HiringOutboxEvent::query()->where('subject', 'hiring.v1.employee.created')->count());
        Queue::assertPushed(PublishOutboxEventJob::class, 3);
    }

    public function test_a_posted_ssn_wins_over_the_document(): void
    {
        $this->signSsnDocument();

        $this->postJson($this->url(), $this->payload(['ssn' => '234-56-7890']), $this->headers())->assertCreated();

        $this->assertSame('234-56-7890', Employee::query()->sole()->ssn);
    }

    public function test_without_any_ssn_the_payload_is_rejected_and_nothing_changes(): void
    {
        $this->postJson($this->url(), $this->payload(), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ssn');

        $this->assertSame(0, Employee::query()->count());
        $this->assertNull($this->applicant->fresh()->employee_id);
    }

    public function test_the_employee_payload_is_validated_like_a_normal_hire(): void
    {
        $this->postJson($this->url(), ['ssn' => '234-56-7890'], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'last_name', 'gender', 'employment_type']);
    }

    public function test_an_ssn_already_on_an_employee_is_rejected(): void
    {
        $this->signSsnDocument();
        Employee::query()->create(['first_name' => 'Old', 'last_name' => 'Hand', 'gender' => 'male', 'ssn' => '123-45-6789', 'employment_type' => 'W2']);

        $this->postJson($this->url(), $this->payload(), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ssn');
        $this->assertNull($this->applicant->fresh()->employee_id);
    }

    public function test_hiring_twice_is_a_conflict(): void
    {
        $this->signSsnDocument();

        $this->postJson($this->url(), $this->payload(), $this->headers())->assertCreated();
        $this->postJson($this->url(), $this->payload(['ssn' => '234-56-7890']), $this->headers())->assertStatus(409);

        $this->assertSame(1, Employee::query()->count());
    }

    public function test_the_hire_transaction_refuses_an_applicant_hired_since_it_was_checked(): void
    {
        $stale = $this->applicant;

        $this->postJson($this->url(), $this->payload(['ssn' => '234-56-7890']), $this->headers())->assertCreated();

        // A second request that already passed the unlocked check on the same applicant.
        try {
            app(ApplicantHireService::class)->hire($stale, $this->payload(['ssn' => '345-67-8901']));
            $this->fail('A second hire went through.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('The applicant is already hired.', $e->getResponse()->getData(true)['message']);
        }

        $this->assertSame(1, Employee::query()->count());
    }

    public function test_the_hire_transaction_refuses_an_applicant_that_is_no_longer_active(): void
    {
        $stale = $this->applicant;
        $this->applicant->newQuery()->whereKey($stale->id)->update(['status' => ApplicantStatus::Withdrawn->value]);

        try {
            app(ApplicantHireService::class)->hire($stale, $this->payload(['ssn' => '345-67-8901']));
            $this->fail('A withdrawn applicant was hired.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('The applicant is not active.', $e->getResponse()->getData(true)['message']);
        }

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_no_audit_row_keeps_the_full_ssn(): void
    {
        $this->signSsnDocument();

        $this->postJson($this->url(), $this->payload(), $this->headers())->assertCreated();

        $audit = AuditLog::query()->where('action', 'create')->sole();
        $this->assertSame('***-**-6789', $audit->action_details['payload']['ssn']);
        // Everything else stays in the audit payload.
        $this->assertSame('Ava', $audit->action_details['payload']['first_name']);
        $this->assertSame('employee.create', $audit->action_details['workflow']);

        foreach (AuditLog::query()->get() as $row) {
            $this->assertStringNotContainsString('123-45-6789', json_encode($row->action_details));
            $this->assertStringNotContainsString('123456789', json_encode($row->action_details));
        }
    }

    public function test_hiring_cancels_the_applicants_future_interview_bookings(): void
    {
        $this->signSsnDocument();
        $future = $this->book('+2 days');
        $past = $this->book('-2 days');

        $this->postJson($this->url(), $this->payload(), $this->headers())->assertCreated();

        $this->assertSame(BookingStatus::Cancelled, $future->fresh()->status);
        $this->assertSame(BookingStatus::Booked, $past->fresh()->status);

        $cancelled = ApplicantEvent::query()->where('type', 'interview_cancelled')->sole();
        $this->assertSame('hired', $cancelled->data['reason']);
        $this->assertSame($future->id, $cancelled->data['booking_id']);
    }

    private function book(string $when): InterviewBooking
    {
        $slot = InterviewSlot::query()->create([
            'store_id' => $this->applicant->opening->store_id,
            'starts_at' => now()->modify($when),
            'ends_at' => now()->modify($when)->addMinutes(30),
            'capacity' => 1,
        ]);

        return InterviewBooking::query()->create(['interview_slot_id' => $slot->id, 'applicant_id' => $this->applicant->id, 'status' => BookingStatus::Booked]);
    }

    public function test_only_active_applicants_can_be_hired(): void
    {
        foreach ([ApplicantStatus::Rejected, ApplicantStatus::Withdrawn] as $status) {
            $this->applicant->forceFill(['status' => $status])->save();

            $this->postJson($this->url(), $this->payload(['ssn' => '234-56-7890']), $this->headers())->assertStatus(409);
        }

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_a_wrong_store_is_a_404(): void
    {
        $stranger = $this->makeApplicant($this->makeOpening($this->makeStore('03759-00002'), $this->makeWorkflow()));

        $this->postJson($this->url($stranger), $this->payload(['ssn' => '234-56-7890']), $this->headers())
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found']);
        $this->postJson('/api/v1/stores/03759-00001/applicants/9999/hire', $this->payload(['ssn' => '234-56-7890']), $this->headers())
            ->assertNotFound();
    }
}
