<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Models\HiringOutboxEvent;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class InterviewSlotApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private Store $store;

    private $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['services.hiring.timezone' => 'America/New_York', 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();
        $this->travelTo('2026-12-02 12:00:00');

        $this->store = $this->makeStore('03759-00001');
        $this->workflow = $this->makeWorkflow();
    }

    private function url(string $path = '', ?Store $store = null): string
    {
        return '/api/v1/stores/'.($store ?? $this->store)->store_number.'/interview-slots'.$path;
    }

    private function slot(array $attributes = [], ?Store $store = null): InterviewSlot
    {
        return InterviewSlot::query()->create(array_merge([
            'store_id' => ($store ?? $this->store)->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addMinutes(30),
            'capacity' => 1,
        ], $attributes));
    }

    private function book(InterviewSlot $slot, array $applicant = [], BookingStatus $status = BookingStatus::Booked): InterviewBooking
    {
        $opening = $this->makeOpening($this->store, $this->workflow);

        return InterviewBooking::query()->create([
            'interview_slot_id' => $slot->id,
            'applicant_id' => $this->makeApplicant($opening, $applicant)->id,
            'status' => $status,
        ]);
    }

    public function test_series_is_split_into_consecutive_slots_in_the_hiring_timezone(): void
    {
        $response = $this->postJson($this->url(), [
            'dates' => ['2026-12-10', '2026-12-11'],
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_minutes' => 30,
            'location' => 'In store',
            'capacity' => 2,
        ], $this->headers())->assertCreated();

        $this->assertCount(8, $response->json('data'));
        $this->assertSame(8, InterviewSlot::query()->count());

        // December: New York is UTC-5, so 09:00 local is 14:00Z.
        $this->assertSame('2026-12-10T14:00:00Z', $response->json('data.0.starts_at'));
        $this->assertSame('2026-12-10T14:30:00Z', $response->json('data.0.ends_at'));
        $this->assertSame('2026-12-10T14:30:00Z', $response->json('data.1.starts_at'));
        $this->assertSame('2026-12-10T16:00:00Z', $response->json('data.3.ends_at'));
        $this->assertSame('2026-12-11T14:00:00Z', $response->json('data.4.starts_at'));
        $this->assertSame(2, $response->json('data.0.capacity'));
        $this->assertSame('In store', $response->json('data.0.location'));
        $this->assertSame('03759-00001', $response->json('data.0.store_number'));
    }

    public function test_series_respects_daylight_saving_time(): void
    {
        $response = $this->postJson($this->url(), [
            'dates' => ['2027-07-01'],
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_minutes' => 60,
        ], $this->headers())->assertCreated();

        // July: New York is UTC-4.
        $this->assertSame('2027-07-01T13:00:00Z', $response->json('data.0.starts_at'));
        $this->assertSame('2027-07-01 13:00:00', InterviewSlot::query()->firstOrFail()->getRawOriginal('starts_at'));
    }

    public function test_series_drops_a_trailing_partial_slot(): void
    {
        $this->postJson($this->url(), [
            'dates' => ['2026-12-10'],
            'start_time' => '09:00',
            'end_time' => '10:10',
            'slot_minutes' => 30,
        ], $this->headers())->assertCreated()->assertJsonCount(2, 'data');
    }

    public function test_series_validation(): void
    {
        $base = ['dates' => ['2026-12-10'], 'start_time' => '09:00', 'end_time' => '11:00', 'slot_minutes' => 30];

        $this->postJson($this->url(), array_merge($base, ['slot_minutes' => 5]), $this->headers())->assertStatus(422)->assertJsonValidationErrors('slot_minutes');
        $this->postJson($this->url(), array_merge($base, ['slot_minutes' => 241]), $this->headers())->assertStatus(422)->assertJsonValidationErrors('slot_minutes');
        $this->postJson($this->url(), array_merge($base, ['end_time' => '08:00']), $this->headers())->assertStatus(422)->assertJsonValidationErrors('end_time');
        $this->postJson($this->url(), array_merge($base, ['end_time' => '09:20']), $this->headers())->assertStatus(422)->assertJsonValidationErrors('slot_minutes');
        $this->postJson($this->url(), array_merge($base, ['dates' => ['2026-12-01']]), $this->headers())->assertStatus(422)->assertJsonValidationErrors('dates');
        $this->postJson($this->url(), array_merge($base, ['capacity' => 51]), $this->headers())->assertStatus(422)->assertJsonValidationErrors('capacity');
        $this->postJson($this->url(), array_merge($base, ['capacity' => 0]), $this->headers())->assertStatus(422)->assertJsonValidationErrors('capacity');

        $this->assertSame(0, InterviewSlot::query()->count());
    }

    public function test_single_slot_is_stored_in_utc(): void
    {
        $response = $this->postJson($this->url(), [
            'starts_at' => '2026-12-10T09:00:00-05:00',
            'ends_at' => '2026-12-10T09:45:00-05:00',
            'location' => 'Back office',
            'notes' => 'Ask for Dana',
            'interviewer_user_id' => $this->authUser->id,
        ], $this->headers())->assertCreated();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame('2026-12-10T14:00:00Z', $response->json('data.0.starts_at'));
        $this->assertSame(1, $response->json('data.0.capacity'));
        $this->assertSame(['id' => 9, 'name' => 'Dana Whitfield'], $response->json('data.0.interviewer'));
        $this->assertNull($response->json('data.0.job_opening'));
        $this->assertSame('Ask for Dana', $response->json('data.0.notes'));
    }

    public function test_a_single_slot_without_an_offset_is_read_in_the_hiring_timezone(): void
    {
        // 09:00 in New York is 14:00 UTC in December: the same as a series would give.
        $naive = $this->postJson($this->url(), [
            'starts_at' => '2026-12-10 09:00:00',
            'ends_at' => '2026-12-10T09:45:00',
        ], $this->headers())->assertCreated();
        $this->assertSame('2026-12-10T14:00:00Z', $naive->json('data.0.starts_at'));
        $this->assertSame('2026-12-10T14:45:00Z', $naive->json('data.0.ends_at'));

        // A value with an offset or Z keeps it.
        $zulu = $this->postJson($this->url(), [
            'starts_at' => '2026-12-10T09:00:00Z',
            'ends_at' => '2026-12-10T09:45:00Z',
        ], $this->headers())->assertCreated();
        $this->assertSame('2026-12-10T09:00:00Z', $zulu->json('data.0.starts_at'));

        $offset = $this->postJson($this->url(), [
            'starts_at' => '2026-12-10T09:00:00+02:00',
            'ends_at' => '2026-12-10T09:45:00+02:00',
        ], $this->headers())->assertCreated();
        $this->assertSame('2026-12-10T07:00:00Z', $offset->json('data.0.starts_at'));

        // Updating reads the same way.
        $slot = $this->slot();
        $this->putJson($this->url('/'.$slot->id), [
            'starts_at' => '2026-12-12 15:00',
            'ends_at' => '2026-12-12 16:00',
        ], $this->headers())->assertOk()->assertJsonPath('data.starts_at', '2026-12-12T20:00:00Z');
    }

    public function test_single_slot_validation(): void
    {
        $this->postJson($this->url(), ['starts_at' => '2026-12-01T09:00:00Z', 'ends_at' => '2026-12-01T10:00:00Z'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->postJson($this->url(), ['starts_at' => '2026-12-10T10:00:00Z', 'ends_at' => '2026-12-10T09:00:00Z'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->postJson($this->url(), [], $this->headers())->assertStatus(422);
        $this->postJson($this->url(), [
            'starts_at' => '2026-12-10T10:00:00Z', 'ends_at' => '2026-12-10T11:00:00Z', 'interviewer_user_id' => 999,
        ], $this->headers())->assertStatus(422)->assertJsonValidationErrors('interviewer_user_id');
    }

    public function test_opening_must_belong_to_the_store(): void
    {
        $other = $this->makeStore('03759-00002');
        $foreign = $this->makeOpening($other, $this->workflow);
        $own = $this->makeOpening($this->store, $this->workflow, ['title' => 'Driver']);
        $body = ['starts_at' => '2026-12-10T10:00:00Z', 'ends_at' => '2026-12-10T11:00:00Z'];

        $this->postJson($this->url(), $body + ['job_opening_id' => $foreign->id], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('job_opening_id');

        $this->postJson($this->url(), $body + ['job_opening_id' => $own->id], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.0.job_opening', ['id' => $own->id, 'title' => 'Driver']);
    }

    public function test_index_lists_the_range_with_bookings_and_counts(): void
    {
        $opening = $this->makeOpening($this->store, $this->workflow, ['title' => 'Driver']);
        $slot = $this->slot(['capacity' => 3, 'job_opening_id' => $opening->id, 'location' => 'Front']);
        $this->book($slot, ['first_name' => 'Zoe', 'last_name' => 'Kim']);
        $this->book($slot, [], BookingStatus::Cancelled);
        $this->book($slot, [], BookingStatus::Attended);
        $later = $this->slot(['starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(20)->addHour()]);
        $this->slot([], $this->makeStore('03759-00002'));

        $response = $this->getJson($this->url(), $this->headers())->assertOk();

        // Default range is today..+14 days: the day-20 slot is out.
        $response->assertJsonCount(1, 'data');
        $row = $response->json('data.0');
        $this->assertSame($slot->id, $row['id']);
        $this->assertSame(3, $row['capacity']);
        $this->assertSame(2, $row['booked_count']);
        $this->assertSame(['id' => $opening->id, 'title' => 'Driver'], $row['job_opening']);
        $this->assertNull($row['interviewer']);
        $this->assertCount(2, $row['bookings']);
        $this->assertSame('Zoe', $row['bookings'][0]['applicant']['first_name']);
        $this->assertSame('Kim', $row['bookings'][0]['applicant']['last_name']);
        $this->assertSame('Applied', $row['bookings'][0]['applicant']['stage_name']);
        $this->assertSame('booked', $row['bookings'][0]['status']);

        $this->getJson($this->url('?from=2026-12-20&to=2026-12-31'), $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $later->id);

        $this->getJson($this->url('?job_opening_id='.$opening->id), $this->headers())
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url('?job_opening_id='.($opening->id + 99)), $this->headers())
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_range_dates_are_read_in_the_hiring_timezone(): void
    {
        // 2026-12-10 23:30 New York is 2026-12-11 04:30Z, still the 10th locally.
        $late = $this->slot(['starts_at' => '2026-12-11 04:30:00', 'ends_at' => '2026-12-11 05:00:00']);

        $this->getJson($this->url('?from=2026-12-10&to=2026-12-10'), $this->headers())
            ->assertOk()->assertJsonPath('data.0.id', $late->id);
        $this->getJson($this->url('?from=2026-12-11&to=2026-12-11'), $this->headers())
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unknown_store_is_not_found(): void
    {
        $this->getJson('/api/v1/stores/99999-99999/interview-slots', $this->headers())->assertNotFound();
    }

    public function test_update_changes_fields(): void
    {
        $slot = $this->slot();

        $this->putJson($this->url('/'.$slot->id), [
            'location' => 'Patio',
            'capacity' => 4,
            'starts_at' => '2026-12-12T15:00:00Z',
            'ends_at' => '2026-12-12T16:00:00Z',
            'notes' => null,
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.location', 'Patio')
            ->assertJsonPath('data.capacity', 4)
            ->assertJsonPath('data.starts_at', '2026-12-12T15:00:00Z');

        $this->putJson($this->url('/'.$slot->id), ['ends_at' => '2026-12-12T14:00:00Z'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
    }

    public function test_moving_a_booked_slot_resets_reminders_and_tells_the_booked_applicants(): void
    {
        $slot = $this->slot(['capacity' => 5, 'location' => 'Back room']);
        $first = $this->book($slot, ['first_name' => 'Ava', 'email' => 'ava@example.com']);
        $second = $this->book($slot, ['first_name' => 'Ben', 'email' => 'ben@example.com']);
        $cancelled = $this->book($slot, ['email' => 'cancelled@example.com'], BookingStatus::Cancelled);
        $withdrawn = $this->book($slot, ['email' => 'withdrawn@example.com', 'status' => ApplicantStatus::Withdrawn]);
        InterviewBooking::query()->update(['reminder_sent_at' => now()]);

        // Closer than the notice an applicant would need: staff may still move it.
        $this->putJson($this->url('/'.$slot->id), ['starts_at' => now()->addMinutes(30)->toIso8601String()], $this->headers())->assertOk();

        $this->assertNull($first->fresh()->reminder_sent_at);
        $this->assertNull($second->fresh()->reminder_sent_at);
        $this->assertNotNull($cancelled->fresh()->reminder_sent_at);

        $mails = HiringOutboxEvent::query()->where('subject', 'notifications.v1.email.send')->get()->map(fn ($row) => $row->payload['data']);
        $this->assertEqualsCanonicalizing(['ava@example.com', 'ben@example.com'], $mails->map(fn ($mail) => $mail['users'][0]['email'])->all());

        $ava = $mails->first(fn ($mail) => $mail['users'][0]['email'] === 'ava@example.com');
        $this->assertSame('Your interview time changed', $ava['subject']);
        $html = $ava['users'][0]['data']['body_html'];
        $this->assertStringContainsString('Hi Ava', $html);
        $this->assertStringContainsString('Wednesday, December 2, 2026 at 7:30 AM EST', $html);
        $this->assertStringContainsString('Back room', $html);
        $this->assertStringContainsString('https://portal.test/applicant/', $html);

        // Changing something else neither emails nor resets anything.
        InterviewBooking::query()->update(['reminder_sent_at' => now()]);
        $this->putJson($this->url('/'.$slot->id), ['location' => 'Patio'], $this->headers())->assertOk();
        $this->assertSame(2, HiringOutboxEvent::query()->where('subject', 'notifications.v1.email.send')->count());
        $this->assertNotNull($first->fresh()->reminder_sent_at);
    }

    public function test_capacity_cannot_drop_below_active_bookings(): void
    {
        $slot = $this->slot(['capacity' => 3]);
        $this->book($slot);
        $this->book($slot);
        $this->book($slot, [], BookingStatus::Cancelled);

        $this->putJson($this->url('/'.$slot->id), ['capacity' => 1], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('capacity');

        $this->putJson($this->url('/'.$slot->id), ['capacity' => 2], $this->headers())
            ->assertOk()->assertJsonPath('data.capacity', 2);
    }

    public function test_slot_of_another_store_is_not_found(): void
    {
        $foreign = $this->slot([], $this->makeStore('03759-00002'));

        $this->putJson($this->url('/'.$foreign->id), ['capacity' => 2], $this->headers())
            ->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->deleteJson($this->url('/'.$foreign->id), [], $this->headers())
            ->assertNotFound();

        $this->assertDatabaseHas('interview_slots', ['id' => $foreign->id]);
    }

    public function test_destroy_is_blocked_while_it_has_bookings(): void
    {
        $slot = $this->slot();
        $booking = $this->book($slot);

        $this->deleteJson($this->url('/'.$slot->id), [], $this->headers())->assertStatus(409);
        $this->assertDatabaseHas('interview_slots', ['id' => $slot->id]);

        $booking->update(['status' => BookingStatus::Cancelled]);

        $this->deleteJson($this->url('/'.$slot->id), [], $this->headers())->assertOk();
        $this->assertDatabaseMissing('interview_slots', ['id' => $slot->id]);
    }

    public function test_global_index_filters_by_store_numbers(): void
    {
        $other = $this->makeStore('03759-00002');
        $third = $this->makeStore('03759-00003');
        $a = $this->slot();
        $b = $this->slot([], $other);
        $this->slot([], $third);

        $both = $this->getJson('/api/v1/interview-slots?storeIds[]=03759-00001&storeIds[]=03759-00002', $this->headers())->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], collect($both->json('data'))->pluck('id')->all());

        $this->getJson('/api/v1/interview-slots?storeIds[]=03759-00002', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.store_number', '03759-00002');

        $this->getJson('/api/v1/interview-slots?storeIds[]=nope', $this->headers())->assertNotFound();

        $this->assertCount(3, $this->getJson('/api/v1/interview-slots', $this->headers())->json('data'));
    }
}
