<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Models\Applicant;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\Store;
use App\Services\Hiring\ApplicantMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class SendInterviewRemindersCommandTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private Store $store;

    private $opening;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['services.hiring.timezone' => 'America/New_York', 'services.lc_portal.url' => 'https://portal.test']);
        $this->travelTo('2026-12-02 12:00:00');

        $this->store = $this->makeStore('03759-00001');
        $this->opening = $this->makeOpening($this->store, $this->makeWorkflow(), ['title' => 'Crew Member']);
    }

    private function booking(string $startsAt, BookingStatus $status = BookingStatus::Booked, array $applicant = [], array $extra = []): InterviewBooking
    {
        $slot = InterviewSlot::query()->create([
            'store_id' => $this->store->id,
            'starts_at' => $startsAt,
            'ends_at' => now()->parse($startsAt)->addMinutes(30),
            'location' => 'In store',
            'capacity' => 1,
        ]);

        return InterviewBooking::query()->create(array_merge([
            'interview_slot_id' => $slot->id,
            'applicant_id' => $this->makeApplicant($this->opening, $applicant)->id,
            'status' => $status,
        ], $extra));
    }

    public function test_it_reminds_applicants_of_interviews_in_the_next_24_hours_once(): void
    {
        $due = $this->booking('2026-12-03 11:00:00', applicant: ['first_name' => 'Ava']); // 06:00 New York tomorrow

        $this->booking('2026-12-03 12:00:01'); // just past 24 h: not yet
        $this->booking('2026-12-02 11:00:00'); // already started
        $this->booking('2026-12-03 10:00:00', BookingStatus::Cancelled);
        $this->booking('2026-12-03 10:00:00', BookingStatus::Attended);
        $this->booking('2026-12-03 10:00:00', applicant: ['status' => ApplicantStatus::Rejected]);
        $this->booking('2026-12-03 10:00:00', extra: ['reminder_sent_at' => now()->subHour()]);

        $sent = [];
        $this->mock(ApplicantMailer::class, function (MockInterface $mock) use (&$sent) {
            $mock->shouldReceive('sendRaw')->once()->andReturnUsing(function (Applicant $applicant, string $subject, string $body) use (&$sent) {
                $sent[] = [$applicant->id, $subject, $body];
            });
        });

        $this->artisan('hiring:send-interview-reminders')->assertSuccessful();

        $this->assertCount(1, $sent);
        [$applicantId, $subject, $body] = $sent[0];
        $this->assertSame($due->applicant_id, $applicantId);
        $this->assertSame('Reminder: your interview on Thursday, December 3', $subject);
        $this->assertStringContainsString('Ava', $body);
        $this->assertStringContainsString('Thursday, December 3, 2026 at 6:00 AM EST', $body);
        $this->assertStringContainsString('In store', $body);
        $this->assertStringContainsString('03759-00001', $body);
        $this->assertStringContainsString('Crew Member', $body);
        $this->assertStringContainsString('href="https://portal.test/applicant/'.$due->applicant->portal_token.'"', $body);

        $this->assertNotNull($due->fresh()->reminder_sent_at);

        // Running again (the schedule is every 15 minutes) sends nothing more.
        $this->artisan('hiring:send-interview-reminders')->assertSuccessful();
    }

    public function test_a_failed_send_is_retried_on_the_next_run(): void
    {
        $booking = $this->booking('2026-12-03 10:00:00');

        $calls = 0;
        $this->mock(ApplicantMailer::class)->shouldReceive('sendRaw')->twice()
            ->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new \RuntimeException('outbox down');
                }
            });

        $this->artisan('hiring:send-interview-reminders')->assertSuccessful();
        $this->assertNull($booking->fresh()->reminder_sent_at);

        $this->artisan('hiring:send-interview-reminders')->assertSuccessful();
        $this->assertNotNull($booking->fresh()->reminder_sent_at);
    }

    public function test_the_html_is_escaped(): void
    {
        $this->booking('2026-12-03 10:00:00', applicant: ['first_name' => '<b>Eve</b>']);

        $this->mock(ApplicantMailer::class)->shouldReceive('sendRaw')->once()
            ->withArgs(fn (Applicant $a, string $subject, string $body) => str_contains($body, '&lt;b&gt;Eve&lt;/b&gt;') && ! str_contains($body, '<b>Eve'));

        $this->artisan('hiring:send-interview-reminders')->assertSuccessful();
    }
}
