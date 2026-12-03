<?php

namespace App\Http\Requests\Api\V1\Public;

use App\Enums\ApplicantStatus;
use App\Enums\DocumentFieldType;
use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Services\Hiring\DocumentSigningService;
use App\Services\Hiring\PortalToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Rules are built from the document's own field snapshot: one per field, by
 * type. The document must belong to the token's applicant (404) and must not
 * be completed yet (409), and the applicant must still be active (409, "This
 * application is closed."); all are decided before any validation message.
 */
class PublicDocumentSubmitRequest extends FormRequest
{
    private ?Applicant $applicant = null;

    private ?ApplicantDocument $document = null;

    public function authorize(): bool
    {
        $document = $this->document();

        if ($this->applicant->status !== ApplicantStatus::Active) {
            throw new HttpResponseException(response()->json(['message' => 'This application is closed.'], 409));
        }

        if ($document->status === DocumentStatus::Completed) {
            throw new HttpResponseException(response()->json(['message' => 'This document is already completed.'], 409));
        }

        return true;
    }

    public function applicant(): Applicant
    {
        $this->document();

        return $this->applicant;
    }

    public function document(): ApplicantDocument
    {
        if ($this->document !== null) {
            return $this->document;
        }

        $applicant = PortalToken::find((string) $this->route('token'));
        $document = $applicant?->documents()->whereKey($this->route('document'))->first();

        if ($document === null) {
            throw new HttpResponseException(response()->json(['message' => 'Not found'], 404));
        }

        $this->applicant = $applicant;

        return $this->document = $document;
    }

    /**
     * A multipart form can only say "true"/"on"; turn those into booleans first.
     */
    protected function prepareForValidation(): void
    {
        $values = $this->input('values');

        if (! is_array($values)) {
            return;
        }

        foreach ($this->document()->fields ?? [] as $field) {
            $key = $field['key'];

            if ($field['type'] === DocumentFieldType::Checkbox->value && isset($values[$key]) && is_string($values[$key])) {
                $values[$key] = filter_var($values[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $this->merge(['values' => $values]);
    }

    public function rules(): array
    {
        $rules = ['values' => ['sometimes', 'array']];

        foreach ($this->document()->fields ?? [] as $field) {
            $key = $field['key'];
            $required = (bool) ($field['required'] ?? false);
            $presence = $required ? ['required'] : ['nullable'];

            switch (DocumentFieldType::from($field['type'])) {
                case DocumentFieldType::Text:
                    $rules["values.{$key}"] = [...$presence, 'string', 'max:1000'];
                    break;
                case DocumentFieldType::Date:
                    $rules["values.{$key}"] = [...$presence, 'date_format:Y-m-d'];
                    break;
                case DocumentFieldType::Checkbox:
                    $rules["values.{$key}"] = $required ? ['accepted'] : ['nullable', 'boolean'];
                    break;
                case DocumentFieldType::Initials:
                case DocumentFieldType::Signature:
                    $rules["values.{$key}"] = [...$presence, function (string $attribute, mixed $value, \Closure $fail): void {
                        if (! DocumentSigningService::isValidPngDataUrl($value)) {
                            $fail('The :attribute must be a PNG image (data URL) of at most 500 KB.');
                        }
                    }];
                    break;
                case DocumentFieldType::Ssn:
                    $rules["values.{$key}"] = [...$presence, function (string $attribute, mixed $value, \Closure $fail): void {
                        if (! DocumentSigningService::isValidSsn($value)) {
                            $fail('The :attribute must be a valid social security number.');
                        }
                    }];
                    break;
                case DocumentFieldType::Upload:
                    $rules["files.{$key}"] = [...$presence, 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'];
                    break;
            }
        }

        return $rules;
    }
}
