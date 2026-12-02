<?php

namespace App\Services\Hiring;

use App\Models\Applicant;
use App\Models\MessageTemplate;

/**
 * STUBS from the foundation (no-ops). The automations agent (B3) replaces the
 * bodies: render the template with MergeFields, then record the outbox event
 * `notifications.v1.email.send` (template `applicant_message`, users:
 * [{email, data:{subject, body_html, store, opening}}]) and an `email_sent`
 * timeline event. The signatures are final.
 *
 * Instance methods: resolve with app(ApplicantMailer::class).
 */
class ApplicantMailer
{
    public function send(Applicant $applicant, MessageTemplate $template, array $extra = [], ?int $userId = null): void
    {
        // Implemented by the automations agent.
    }

    public function sendRaw(Applicant $applicant, string $subject, string $bodyHtml, ?int $userId = null): void
    {
        // Implemented by the automations agent.
    }
}
