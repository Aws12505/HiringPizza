<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\ApplicantStatus;
use App\Models\Applicant;
use App\Services\Hiring\ApplicantDocumentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class DocumentSendRequest extends FormRequest
{
    private ?Applicant $applicant = null;

    /**
     * Wrong store is a 404 and a closed applicant a 409, before any validation.
     */
    public function authorize(): bool
    {
        $this->applicant();

        return true;
    }

    public function rules(): array
    {
        return [
            'document_template_ids' => ['required', 'array', 'min:1'],
            'document_template_ids.*' => ['integer', 'distinct', 'exists:document_templates,id'],
        ];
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

        if ($applicant->status !== ApplicantStatus::Active) {
            throw new HttpResponseException(response()->json(['message' => 'The applicant is not active.'], 409));
        }

        return $this->applicant = $applicant;
    }
}
