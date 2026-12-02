<?php

namespace App\Services\Hiring;

use App\Models\Applicant;
use Illuminate\Support\Collection;

/**
 * STUB from the foundation. The documents agent (B5) replaces the body:
 * snapshot each template into an applicant_documents row, email the portal
 * link, record `documents_sent`. The signature is final.
 *
 * Instance method: resolve with app(ApplicantDocumentService::class).
 *
 * @return Collection<int, \App\Models\ApplicantDocument>
 */
class ApplicantDocumentService
{
    public function send(Applicant $applicant, array $templateIds, ?int $userId = null): Collection
    {
        // Implemented by the documents agent.
        return new Collection;
    }
}
