<?php

namespace App\Console\Commands;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Models\InterviewBooking;
use App\Services\Hiring\ApplicantMailer;
use App\Services\Hiring\InterviewService;
use App\Services\Hiring\PortalToken;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Emails each applicant a reminder once their interview is within 24 hours.
 * One reminder per booking (reminder_sent_at), so running it every 15 minutes
 * is safe; a failed send is retried on the next run.
 */
class SendInterviewRemindersCommand extends Command
{
    protected $signature = 'hiring:send-interview-reminders';

    protected $description = 'Email applicants a reminder of interviews starting within the next 24 hours';

    public function handle(ApplicantMailer $mailer): int
    {
        $sent = 0;

        InterviewBooking::query()
            ->where('status', BookingStatus::Booked->value)
            ->whereNull('reminder_sent_at')
            ->whereHas('slot', fn ($query) => $query->whereBetween('starts_at', [now(), now()->addHours(24)]))
            ->whereHas('applicant', fn ($query) => $query->where('status', ApplicantStatus::Active->value))
            ->with(['slot', 'applicant.opening.store'])
            ->orderBy('id')
            ->get()
            ->each(function (InterviewBooking $booking) use ($mailer, &$sent): void {
                try {
                    $applicant = $booking->applicant;
                    $starts = $booking->slot->starts_at->copy()->timezone(InterviewService::timezone());

                    $mailer->sendRaw(
                        $applicant,
                        'Reminder: your interview on '.$starts->format('l, F j'),
                        $this->body($booking),
                    );

                    $booking->forceFill(['reminder_sent_at' => now()])->save();
                    $sent++;
                } catch (\Throwable $e) {
                    Log::warning('Interview reminder failed', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
                }
            });

        $this->info("Sent {$sent} interview reminder(s).");

        return self::SUCCESS;
    }

    private function body(InterviewBooking $booking): string
    {
        $applicant = $booking->applicant;
        $starts = $booking->slot->starts_at->copy()->timezone(InterviewService::timezone());
        $location = $booking->slot->location ?: $applicant->opening?->location_label;

        $html = '<p>Hi '.e($applicant->first_name).',</p>'
            .'<p>This is a reminder of your interview'
            .($applicant->opening ? ' for <strong>'.e($applicant->opening->title).'</strong>' : '')
            .' on <strong>'.e($starts->format('l, F j, Y \a\t g:i A T')).'</strong>.</p>';

        if ($location) {
            $html .= '<p>Location: '.e($location).'</p>';
        }

        if ($storeNumber = $applicant->opening?->store?->store_number) {
            $html .= '<p>Store: '.e($storeNumber).'</p>';
        }

        return $html.'<p>Can\'t make it? <a href="'.e(PortalToken::url($applicant)).'">Pick another time</a>.</p>';
    }
}
