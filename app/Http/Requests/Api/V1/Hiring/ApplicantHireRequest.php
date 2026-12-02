<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\DocumentFieldType;
use App\Enums\DocumentStatus;
use App\Http\Requests\Api\V1\EmployeeWorkflowStoreRequest;
use App\Models\Applicant;
use App\Services\Hiring\ApplicantDocumentService;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The same payload as creating an employee. The one difference: when `ssn` is
 * missing, the SSN the applicant entered on a completed document is used, so
 * staff never have to see or retype it.
 */
class ApplicantHireRequest extends EmployeeWorkflowStoreRequest
{
    private ?Applicant $applicant = null;

    /**
     * Wrong store is a 404; a hired, rejected or withdrawn applicant a 409.
     * Both come before any validation message.
     */
    public function authorize(): bool
    {
        $this->applicant();

        return true;
    }

    public function applicant(): Applicant
    {
        if ($this->applicant !== null) {
            return $this->applicant;
        }

        $applicant = app(ApplicantDocumentService::class)
            ->applicantInStore((string) $this->route('storeId'), $this->route('applicant'));

        if ($applicant === null) {
            throw new HttpResponseException(response()->json(['message' => 'Not found'], 404));
        }

        if ($applicant->employee_id !== null || $applicant->status === ApplicantStatus::Hired) {
            throw new HttpResponseException(response()->json(['message' => 'The applicant is already hired.'], 409));
        }

        if ($applicant->status !== ApplicantStatus::Active) {
            throw new HttpResponseException(response()->json(['message' => 'The applicant is not active.'], 409));
        }

        return $this->applicant = $applicant;
    }

    protected function prepareForValidation(): void
    {
        if (blank($this->input('ssn'))) {
            $ssn = $this->ssnFromDocuments();

            if ($ssn !== null) {
                $this->merge(['ssn' => $ssn]);
            }
        }

        parent::prepareForValidation();
    }

    private function ssnFromDocuments(): ?string
    {
        $documents = $this->applicant()->documents()
            ->where('status', DocumentStatus::Completed->value)
            ->orderBy('completed_at')
            ->get();

        foreach ($documents as $document) {
            foreach ($document->fields ?? [] as $field) {
                if ($field['type'] !== DocumentFieldType::Ssn->value) {
                    continue;
                }

                $value = $document->values[$field['key']] ?? null;

                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }
}
