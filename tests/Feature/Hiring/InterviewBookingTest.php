<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\JobOpening;
use App\Models\Store;
use App\Services\Hiring\AutomationEngine;
use App\Services\Hiring\InterviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class InterviewBookingTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private Store $store;

    private $workflow;

    private JobOpening $opening;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['services.hiring.timezone' => 'America/New_York', 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();
        $this->travelTo('2026-12-02 12:00:00');

        $this->store = $this->makeStore('03759-00001');
        $this->workflow = $this->makeWorkflow();
        $this->opening = $this->makeOpening($this->store, $this->workflow);
    }

    private function slot(array $attributes = []): InterviewSlot
    {
        return InterviewSlot::query()->create(array_merge([
            'store_id' => $this->store->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addMinutes(30),
            'capacity' => 1,
            'location' => 'In store',
        ], $attributes));
    }

    private function applicant(array $attributes = []): Applicant
    {
        return $this->makeApplicant($this->opening, $attributes);
    }

    private function bookUrl(Applicant $applicant, ?Store $store = null): string
    {
        return '/api/v1/stores/'.($store ?? $this->store)->store_number.'/applicants/'.$applicant->id.'/bookings';
    }

    private function outcomeUrl(InterviewBooking $booking, ?Store $store = null): string
    {
        return '/api/v1/stores/'.($store ?? $this->store)->store_number.'/interview-bookings/'.$booking->id.'/outcome';
    }

    /**
     * @return array<int, string> every trigger fired, in order
     */
    private function recordTriggers(): \ArrayObject
    {
        $fired = new \ArrayObject;

        $this->mock(AutomationEngine::class, function (MockInterface $mock) use ($fired) {
            $mock->shouldReceive('fire')->andReturnUsing(function (Applicant $applicant, string $trigger) use ($fired) {
                $fired->append([$applicant->id, $trigger]);
            });
        });

        return $fired;
    }

    public function test_staff_books_an_applicant_in_any_stage(): void
    {
        $fired = $this->recordTriggers();
        $applicant = $this->applicant(); // still in the first stage
        $slot = $this->slot();

        $response = $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $slot->id], $this->headers())
            ->assertCreated();

        $response->assertJsonPath('data.status', 'booked')
            ->assertJsonPath('data.applicant_id', $applicant->id)
            ->assertJsonPath('data.interview_slot_id', $slot->id)
            ->assertJsonPath('data.location', 'In store')
            ->assertJsonPath('data.starts_at', $slot->starts_at->toIso8601ZuluString());

        $this->assertDatabaseHas('interview_bookings', ['applicant_id' => $applicant->id, 'interview_slot_id' => $slot->id, 'status' => 'booked']);

        $event = $applicant->events()->where('type', 'interview_booked')->firstOrFail();
        $this->assertSame('user', $event->actor);
        $this->assertSame($this->authUser->id, $event->user_id);
        $this->assertSame($slot->id, $event->data['slot_id']);
        $this->assertSame('In store', $event->data['location']);
        $this->assertSame($slot->starts_at->toIso8601ZuluString(), $event->data['starts_at']);

        $this->assertSame([[$applicant->id, 'interview_booked']], $fired->getArrayCopy());
    }

    public function test_booking_needs_the_minimum_notice(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant();

        // Default notice is 2 hours.
        $soon = $this->slot(['starts_at' => now()->addMinutes(90), 'ends_at' => now()->addMinutes(120)]);
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $soon->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');

        $ok = $this->slot(['starts_at' => now()->addHours(3), 'ends_at' => now()->addHours(4)]);
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $ok->id], $this->headers())->assertCreated();

        // The stage can ask for more.
        $this->workflow->stages()->where('type', StageType::Interview->value)->first()
            ->update(['settings' => ['location' => 'In store', 'min_notice_hours' => 24]]);
        $tomorrow = $this->slot(['starts_at' => now()->addHours(23), 'ends_at' => now()->addHours(24)]);
        $this->postJson($this->bookUrl($this->applicant()), ['interview_slot_id' => $tomorrow->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');
    }

    public function test_capacity_is_enforced_and_cancelled_bookings_free_a_place(): void
    {
        $this->recordTriggers();
        $slot = $this->slot(['capacity' => 1]);
        $first = $this->applicant();
        $second = $this->applicant();

        $this->postJson($this->bookUrl($first), ['interview_slot_id' => $slot->id], $this->headers())->assertCreated();
        $this->postJson($this->bookUrl($second), ['interview_slot_id' => $slot->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');

        $this->assertSame(1, InterviewBooking::query()->where('interview_slot_id', $slot->id)->count());

        InterviewBooking::query()->where('applicant_id', $first->id)->update(['status' => 'cancelled']);

        $this->postJson($this->bookUrl($second), ['interview_slot_id' => $slot->id], $this->headers())->assertCreated();
    }

    public function test_rebooking_cancels_the_previous_future_booking(): void
    {
        $fired = $this->recordTriggers();
        $applicant = $this->applicant();
        $old = $this->slot();
        $new = $this->slot(['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addMinutes(30)]);

        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $old->id], $this->headers())->assertCreated();
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $new->id], $this->headers())->assertCreated();

        $this->assertSame('cancelled', InterviewBooking::query()->where('interview_slot_id', $old->id)->value('status')->value);
        $this->assertSame('booked', InterviewBooking::query()->where('interview_slot_id', $new->id)->value('status')->value);
        $this->assertSame(1, InterviewBooking::query()->where('applicant_id', $applicant->id)->where('status', 'booked')->count());

        $cancelled = $applicant->events()->where('type', 'interview_cancelled')->firstOrFail();
        $this->assertSame('rescheduled', $cancelled->data['reason']);
        $this->assertSame($old->id, $cancelled->data['slot_id']);
        $this->assertSame(2, $applicant->events()->where('type', 'interview_booked')->count());
        $this->assertCount(2, $fired);
    }

    public function test_a_past_booking_is_not_touched_by_a_new_one(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant();
        $past = $this->slot(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addMinutes(30)]);
        $attended = InterviewBooking::query()->create(['interview_slot_id' => $past->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);

        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $this->slot()->id], $this->headers())->assertCreated();

        $this->assertSame(BookingStatus::Booked, $attended->fresh()->status);
        $this->assertSame(0, $applicant->events()->where('type', 'interview_cancelled')->count());
    }

    public function test_booking_the_same_slot_twice_is_rejected(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant();
        $slot = $this->slot(['capacity' => 5]);

        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $slot->id], $this->headers())->assertCreated();
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $slot->id], $this->headers())->assertStatus(422);

        $this->assertSame(1, InterviewBooking::query()->count());
    }

    public function test_booking_rules_about_who_and_where(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant();
        $otherStore = $this->makeStore('03759-00002');
        $otherOpening = $this->makeOpening($this->store, $this->workflow, ['title' => 'Driver']);

        // A slot of another store.
        $foreign = $this->slot(['store_id' => $otherStore->id]);
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $foreign->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');

        // A slot meant for another opening.
        $driverSlot = $this->slot(['job_opening_id' => $otherOpening->id]);
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $driverSlot->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');

        // A slot for this opening is fine.
        $own = $this->slot(['job_opening_id' => $this->opening->id]);
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $own->id], $this->headers())->assertCreated();

        // Unknown slot.
        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => 99999], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');

        // An applicant of another store is not found through this store.
        $stranger = $this->makeApplicant($this->makeOpening($otherStore, $this->workflow));
        $this->postJson($this->bookUrl($stranger), ['interview_slot_id' => $this->slot()->id], $this->headers())->assertNotFound();
    }

    public function test_inactive_applicants_cannot_be_booked(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant(['status' => ApplicantStatus::Rejected]);

        $this->postJson($this->bookUrl($applicant), ['interview_slot_id' => $this->slot()->id], $this->headers())
            ->assertStatus(409);

        $this->assertSame(0, InterviewBooking::query()->count());
    }

    public function test_the_locked_portal_booking_rechecks_the_interview_stage(): void
    {
        // The portal checked the stage, then the applicant was moved out of it.
        $this->recordTriggers();
        $applicant = $this->applicant(['hiring_workflow_stage_id' => $this->workflow->stages()->where('type', StageType::Review->value)->firstOrFail()->id]);

        try {
            app(InterviewService::class)->book($applicant, $this->slot(), 'applicant', null, true);
            $this->fail('The booking should have been refused.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('Interviews cannot be scheduled right now.', $e->getResponse()->getData(true)['message']);
        }

        $this->assertSame(0, InterviewBooking::query()->count());

        // Staff are not held to the stage.
        app(InterviewService::class)->book($applicant, $this->slot(), 'user', $this->authUser->id);
        $this->assertSame(1, InterviewBooking::query()->count());
    }

    public function test_two_bookings_into_one_place_leave_the_second_rejected(): void
    {
        // The service is the one place both staff and the portal go through.
        $this->recordTriggers();
        $slot = $this->slot(['capacity' => 1]);
        $service = app(InterviewService::class);

        $service->book($this->applicant(), $slot, 'user', $this->authUser->id);

        try {
            $service->book($this->applicant(), $slot, 'applicant');
            $this->fail('The second booking should have been rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('interview_slot_id', $e->errors());
        }

        $this->assertSame(1, InterviewBooking::query()->where('interview_slot_id', $slot->id)->count());
    }

    public function test_outcome_attended_fires_the_trigger_and_records_the_timeline(): void
    {
        $fired = $this->recordTriggers();
        $applicant = $this->applicant();
        $booking = InterviewBooking::query()->create(['interview_slot_id' => $this->slot()->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);

        $this->postJson($this->outcomeUrl($booking), ['status' => 'attended', 'note' => 'Strong'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'attended')
            ->assertJsonPath('data.outcome_note', 'Strong');

        $this->assertSame('attended', $booking->fresh()->status->value);
        $this->assertSame('Strong', $booking->fresh()->outcome_note);
        $this->assertSame([[$applicant->id, 'interview_attended']], $fired->getArrayCopy());

        $event = $applicant->events()->where('type', 'interview_outcome')->firstOrFail();
        $this->assertSame('user', $event->actor);
        $this->assertSame('attended', $event->data['status']);
        $this->assertSame('Strong', $event->data['note']);

        // Saying the same thing again changes nothing and fires nothing.
        $this->postJson($this->outcomeUrl($booking), ['status' => 'attended'], $this->headers())->assertOk();
        $this->assertCount(1, $fired);
        $this->assertSame(1, $applicant->events()->where('type', 'interview_outcome')->count());
    }

    public function test_outcome_no_show_fires_its_trigger(): void
    {
        $fired = $this->recordTriggers();
        $applicant = $this->applicant();
        $booking = InterviewBooking::query()->create(['interview_slot_id' => $this->slot()->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);

        $this->postJson($this->outcomeUrl($booking), ['status' => 'no_show'], $this->headers())->assertOk();

        $this->assertSame([[$applicant->id, 'interview_no_show']], $fired->getArrayCopy());
    }

    public function test_outcome_cancelled_fires_nothing(): void
    {
        $this->mock(AutomationEngine::class)->shouldNotReceive('fire');
        $applicant = $this->applicant();
        $booking = InterviewBooking::query()->create(['interview_slot_id' => $this->slot()->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);

        $this->postJson($this->outcomeUrl($booking), ['status' => 'cancelled', 'note' => 'Called to cancel'], $this->headers())
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', $booking->fresh()->status->value);
        $this->assertSame('cancelled', $applicant->events()->where('type', 'interview_outcome')->firstOrFail()->data['status']);
    }

    public function test_outcome_validation_and_scope(): void
    {
        $this->recordTriggers();
        $applicant = $this->applicant();
        $booking = InterviewBooking::query()->create(['interview_slot_id' => $this->slot()->id, 'applicant_id' => $applicant->id, 'status' => BookingStatus::Booked]);
        $otherStore = $this->makeStore('03759-00002');

        $this->postJson($this->outcomeUrl($booking), ['status' => 'booked'], $this->headers())->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson($this->outcomeUrl($booking), [], $this->headers())->assertStatus(422);
        $this->postJson($this->outcomeUrl($booking, $otherStore), ['status' => 'attended'], $this->headers())->assertNotFound();
        $this->assertSame('booked', $booking->fresh()->status->value);

        $booking->update(['status' => BookingStatus::Cancelled]);
        $this->postJson($this->outcomeUrl($booking), ['status' => 'attended'], $this->headers())->assertStatus(409);
    }
}
