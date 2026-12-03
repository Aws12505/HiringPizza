<?php

namespace App\Services\Hiring;

use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\DocumentTemplate;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sends document templates to an applicant. Each send snapshots the template
 * (merge fields filled in, field list copied), so editing or deleting the
 * template later never changes what the applicant was asked to sign.
 */
class ApplicantDocumentService
{
    /**
     * A template that is already out (sent or viewed, not completed) is not sent
     * again; the existing document is returned in its place.
     *
     * @param  array<int, int|string>  $templateIds
     * @return Collection<int, ApplicantDocument>
     */
    public function send(Applicant $applicant, array $templateIds, ?int $userId = null): Collection
    {
        $templateIds = array_values(array_unique(array_map('intval', $templateIds)));

        return DB::transaction(function () use ($applicant, $templateIds, $userId) {
            $documents = new Collection;
            $sent = [];

            $templates = DocumentTemplate::query()->with('fieldRows')->whereIn('id', $templateIds)->get()->keyBy('id');

            foreach ($templateIds as $templateId) {
                $template = $templates->get($templateId);

                if ($template === null) {
                    continue;
                }

                $open = $applicant->documents()
                    ->where('document_template_id', $template->id)
                    ->where('status', '!=', DocumentStatus::Completed->value)
                    ->first();

                if ($open !== null) {
                    $documents->push($open);

                    continue;
                }

                $documents->push($applicant->documents()->create([
                    'document_template_id' => $template->id,
                    'name' => $template->name,
                    'body' => MergeFields::render($template->body, $applicant),
                    'fields' => $template->fields,
                    'status' => DocumentStatus::Sent,
                    'sent_by_user_id' => $userId,
                ]));
                $sent[] = $template->name;
            }

            if ($sent !== []) {
                ApplicantTimeline::record(
                    $applicant,
                    'documents_sent',
                    ['documents' => $sent],
                    $userId === null ? 'system' : 'user',
                    $userId,
                );
            }

            return $documents;
        });
    }

    /**
     * The applicant when they belong to the store (by store number), else null.
     */
    public function applicantInStore(string $storeNumber, int|string $applicantId): ?Applicant
    {
        $store = Store::query()->where('store_number', $storeNumber)->first();

        if ($store === null) {
            return null;
        }

        return Applicant::query()
            ->whereKey($applicantId)
            ->whereHas('opening', fn ($query) => $query->where('store_id', $store->id))
            ->first();
    }
}
