<?php

namespace App\Services\Hiring;

use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\MessageTemplate;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use App\Support\RichText;
use Illuminate\Support\Facades\DB;

/**
 * Email to an applicant, sent through NotificationsPizza: a message template (or
 * raw subject/body) is rendered with the merge fields, then written to the
 * outbox as `notifications.v1.email.send` and logged on the applicant's
 * timeline. An applicant without an email address is skipped silently.
 *
 * Instance methods: resolve with app(ApplicantMailer::class).
 */
class ApplicantMailer
{
    public function send(Applicant $applicant, MessageTemplate $template, array $extra = [], ?int $userId = null): void
    {
        $this->deliver($applicant, $template->subject, $template->body, $extra, $template->id, $userId);
    }

    public function sendRaw(Applicant $applicant, string $subject, string $bodyHtml, ?int $userId = null): void
    {
        $this->deliver($applicant, $subject, $bodyHtml, [], null, $userId);
    }

    private function deliver(
        Applicant $applicant,
        string $subject,
        string $body,
        array $extra,
        ?int $templateId,
        ?int $userId,
    ): void {
        $email = trim((string) $applicant->email);

        if ($email === '') {
            return;
        }

        $extra += ['portal_link' => PortalToken::url($applicant)];

        $subject = MergeFields::render($subject, $applicant, $extra, false);
        $bodyHtml = RichText::clean(MergeFields::render($body, $applicant, $extra, true));
        $opening = $applicant->opening()->first();

        DB::transaction(function () use ($applicant, $email, $subject, $bodyHtml, $opening, $templateId, $userId) {
            $this->recordEvent('notifications.v1.email.send', [
                'template' => 'applicant_message',
                'subject' => $subject,
                'users' => [[
                    'email' => $email,
                    'data' => [
                        'subject' => $subject,
                        'body_html' => $bodyHtml,
                        'store' => (string) $opening?->store()->value('store_number'),
                        'opening' => (string) $opening?->title,
                    ],
                ]],
                'attachments' => [],
            ]);

            ApplicantTimeline::record($applicant, 'email_sent', [
                'subject' => $subject,
                'message_template_id' => $templateId,
            ], $userId !== null ? 'user' : 'system', $userId);
        });
    }

    private function recordEvent(string $subject, array $data): void
    {
        $factory = app(HiringEventFactory::class);
        $outbox = app(HiringOutboxService::class);

        $envelope = $factory->make($subject, $data);
        $row = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }
}
