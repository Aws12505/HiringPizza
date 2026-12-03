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
use App\Services\Hiring\PortalToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class PublicInterviewTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private Store $store;

    private $workflow;

    private JobOpening $opening;

    private string $token;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['services.hiring.timezone' => 'America/New_York', 'services.lc_portal.url' => 'https://portal.test']);
        $this->travelTo('2026-12-02 12:00:00');

        $this->store = $this->makeStore('03759-00001');
        $this->workflow = $this->makeWorkflow();
        $this->opening = $this->makeOpening($this->store, $this->workflow);

        [$this->applicant, $this->token] = $this->applicantInInterview();
    }

    /**
     * @return array{0: Applicant, 1: string}
     */
    private function applicantInInterview(array $attributes = [], ?JobOpening $opening = null): array
    {
        $issued = PortalToken::issue();
        $stage = $this->workflow->stages()->where('type', StageType::Interview->value)->firstOrFail();

        $applicant = $this->makeApplicant($opening ?? $this->opening, array_merge([
            'hiring_workflow_stage_id' => $stage->id,
            'portal_token' => $issued['plain'],
            'portal_token_hash' => $issued['hash'],
        ], $attributes));

        return [$applicant, $issued['plain']];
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

    private function url(string $path = '', ?string $token = null): string
    {
        return '/api/v1/public/applicant/'.($token ?? $this->token).$path;
    }

    public function test_slots_lists_open_slots_in_time_order(): void
    {
        $later = $this->slot(['starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(), 'location' => 'Back']);
        $sooner = $this->slot();

        $response = $this->getJson($this->url('/slots'))->assertOk();

        $response->assertJsonPath('timezone', 'America/New_York');
        $this->assertSame([$sooner->id, $later->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame([
            'id' => $sooner->id,
            'starts_at' => $sooner->starts_at->toIso8601ZuluString(),
            'ends_at' => $sooner->ends_at->toIso8601ZuluString(),
            'location' => 'In store',
        ], $response->json('data.0'));
    }

    public function test_slots_leave_out_what_the_applicant_cannot_take(): void
    {
        $otherStore = $this->makeStore('03759-00002');
        $otherOpening = $this->makeOpening($this->store, $this->workflow, ['title' => 'Driver']);

        $this->slot(['starts_at' => now()->addMinutes(90), 'ends_at' => now()->addMinutes(120)]); // inside the 2 h notice
        $this->slot(['starts_at' => now()->addDays(22), 'ends_at' => now()->addDays(22)->addHour()]); // beyond 21 days
        $this->slot(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]); // past
        $this->slot(['store_id' => $otherStore->id]);
        $this->slot(['job_opening_id' => $otherOpening->id]);

        $full = $this->slot(['capacity' => 1]);
        InterviewBooking::query()->create([
            'interview_slot_id' => $full->id,
            'applicant_id' => $this->applicantInInterview()[0]->id,
            'status' => BookingStatus::Booked,
        ]);

        $freed = $this->slot(['capacity' => 1]);
        InterviewBooking::query()->create([
            'interview_slot_id' => $freed->id,
            'applicant_id' => $this->applicantInInterview()[0]->id,
            'status' => BookingStatus::Cancelled,
        ]);

        $own = $this->slot(['job_opening_id' => $this->opening->id]);
        $edge = $this->slot(['starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(3)]); // exactly the notice

        $ids = collect($this->getJson($this->url('/slots'))->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$edge->id, $freed->id, $own->id], $ids);
    }

    public function test_slots_and_booking_are_closed_outside_the_interview_stage(): void
    {
        $slot = $this->slot();
        [, $collectToken] = $this->applicantInInterview([
            'hiring_workflow_stage_id' => $this->workflow->firstStage()->id,
        ]);
        [, $rejectedToken] = $this->applicantInInterview(['status' => ApplicantStatus::Rejected]);

        foreach ([$collectToken, $rejectedToken] as $token) {
            $this->getJson($this->url('/slots', $token))->assertStatus(409);
            $this->postJson($this->url('/bookings', $token), ['interview_slot_id' => $slot->id])->assertStatus(409);
        }

        $this->assertSame(0, InterviewBooking::query()->count());
    }

    public function test_unknown_token_is_not_found(): void
    {
        $slot = $this->slot();

        $this->getJson($this->url('/slots', 'nope'))->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->postJson($this->url('/bookings', 'nope'), ['interview_slot_id' => $slot->id])->assertNotFound();
        $this->postJson($this->url('/bookings/1/cancel', 'nope'))->assertNotFound();
    }

    public function test_applicant_books_a_slot(): void
    {
        $fired = [];
        $this->mock(AutomationEngine::class)->shouldReceive('fire')->once()
            ->andReturnUsing(function (Applicant $applicant, string $trigger) use (&$fired) {
                $fired[] = [$applicant->id, $trigger];
            });
        $slot = $this->slot();

        $response = $this->postJson($this->url('/bookings'), ['interview_slot_id' => $slot->id])->assertCreated();

        $booking = InterviewBooking::query()->firstOrFail();
        $this->assertSame([
            'id' => $booking->id,
            'status' => 'booked',
            'starts_at' => $slot->starts_at->toIso8601ZuluString(),
            'ends_at' => $slot->ends_at->toIso8601ZuluString(),
            'location' => 'In store',
        ], $response->json('data'));

        $this->assertSame([[$this->applicant->id, 'interview_booked']], $fired);

        $event = $this->applicant->events()->where('type', 'interview_booked')->firstOrFail();
        $this->assertSame('applicant', $event->actor);
        $this->assertNull($event->user_id);
    }

    public function test_booking_validation_and_rules(): void
    {
        $this->postJson($this->url('/bookings'), [])->assertStatus(422)->assertJsonValidationErrors('interview_slot_id');
        $this->postJson($this->url('/bookings'), ['interview_slot_id' => 99999])->assertStatus(422);

        $full = $this->slot();
        InterviewBooking::query()->create([
            'interview_slot_id' => $full->id,
            'applicant_id' => $this->applicantInInterview()[0]->id,
            'status' => BookingStatus::Booked,
        ]);
        $this->postJson($this->url('/bookings'), ['interview_slot_id' => $full->id])->assertStatus(422);

        $soon = $this->slot(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        $this->postJson($this->url('/bookings'), ['interview_slot_id' => $soon->id])->assertStatus(422);

        $foreign = $this->slot(['store_id' => $this->makeStore('03759-00002')->id]);
        $this->postJson($this->url('/bookings'), ['interview_slot_id' => $foreign->id])->assertStatus(422);

        $this->assertSame(0, InterviewBooking::query()->where('applicant_id', $this->applicant->id)->count());
    }

    public function test_booking_again_reschedules(): void
    {
        $first = $this->slot();
        $second = $this->slot(['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addMinutes(30)]);

        $this->postJson($this->url('/bookings'), ['interview_slot_id' => $first->id])->assertCreated();
        $this->postJson($this->url('/bookings'), ['interview_slot_id' => $second->id])->assertCreated();

        $this->assertSame('cancelled', InterviewBooking::query()->where('interview_slot_id', $first->id)->value('status')->value);
        $this->assertSame('booked', InterviewBooking::query()->where('interview_slot_id', $second->id)->value('status')->value);

        // The freed place can be taken by someone else.
        [, $otherToken] = $this->applicantInInterview();
        $this->postJson($this->url('/bookings', $otherToken), ['interview_slot_id' => $first->id])->assertCreated();
    }

    public function test_applicant_cancels_their_own_booking(): void
    {
        $slot = $this->slot();
        $bookingId = $this->postJson($this->url('/bookings'), ['interview_slot_id' => $slot->id])->json('data.id');

        $this->postJson($this->url("/bookings/{$bookingId}/cancel"))
            ->assertOk()
            ->assertJsonPath('data.id', $bookingId)
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', InterviewBooking::query()->findOrFail($bookingId)->status->value);

        $event = $this->applicant->events()->where('type', 'interview_cancelled')->firstOrFail();
        $this->assertSame('applicant', $event->actor);
        $this->assertSame($bookingId, $event->data['booking_id']);

        // Cancelling twice is a conflict, and the place is open again.
        $this->postJson($this->url("/bookings/{$bookingId}/cancel"))->assertStatus(409);
        $this->assertCount(1, $this->getJson($this->url('/slots'))->json('data'));
    }

    public function test_applicant_cannot_cancel_someone_elses_booking(): void
    {
        [$other] = $this->applicantInInterview();
        $booking = InterviewBooking::query()->create([
            'interview_slot_id' => $this->slot()->id,
            'applicant_id' => $other->id,
            'status' => BookingStatus::Booked,
        ]);

        $this->postJson($this->url("/bookings/{$booking->id}/cancel"))->assertNotFound();
        $this->postJson($this->url('/bookings/99999/cancel'))->assertNotFound();

        $this->assertSame('booked', $booking->fresh()->status->value);
    }

    public function test_a_booking_that_is_not_booked_or_already_started_cannot_be_cancelled(): void
    {
        $attended = InterviewBooking::query()->create([
            'interview_slot_id' => $this->slot()->id,
            'applicant_id' => $this->applicant->id,
            'status' => BookingStatus::Attended,
        ]);
        $this->postJson($this->url("/bookings/{$attended->id}/cancel"))->assertStatus(409);

        $attended->update(['status' => BookingStatus::Booked]);
        $this->travelTo($attended->slot->starts_at->copy()->addMinute());

        $this->postJson($this->url("/bookings/{$attended->id}/cancel"))->assertStatus(409);
        $this->assertSame('booked', $attended->fresh()->status->value);
    }
}
