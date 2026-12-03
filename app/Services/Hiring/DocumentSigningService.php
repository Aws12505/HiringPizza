<?php

namespace App\Services\Hiring;

use App\Enums\DocumentFieldType;
use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The applicant side of a document: what the portal shows, and what happens
 * when it is signed. Signed values are stored encrypted on the row; uploads and
 * the rendered PDF live on the private `local` disk only. The PDF carries the
 * SSN masked, never in full.
 */
class DocumentSigningService
{
    public const DISK = 'local';

    public const MAX_SIGNATURE_BYTES = 512000;

    private const PNG_PREFIX = 'data:image/png;base64,';

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    /**
     * First open of a sent document: viewed + timeline.
     */
    public function markViewed(ApplicantDocument $document): void
    {
        if ($document->status !== DocumentStatus::Sent) {
            return;
        }

        $document->forceFill(['status' => DocumentStatus::Viewed, 'viewed_at' => now()])->save();

        ApplicantTimeline::record($document->applicant()->firstOrFail(), 'document_viewed', [
            'document_id' => $document->id,
            'name' => $document->name,
        ], 'applicant');
    }

    /**
     * What the portal receives for one document.
     *
     * @return array{id:int,name:string,status:string,body:string,fields:array<int,array<string,mixed>>}
     */
    public function present(ApplicantDocument $document, Applicant $applicant): array
    {
        $completed = $document->status === DocumentStatus::Completed;
        $values = $completed ? ($document->values ?? []) : [];

        $fields = [];

        foreach ($document->fields ?? [] as $field) {
            $type = DocumentFieldType::tryFrom((string) $field['type']);
            $stored = $values[$field['key']] ?? null;

            $fields[] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'required' => (bool) ($field['required'] ?? false),
                'value' => $completed
                    ? $this->completedValue($type, $stored)
                    : $this->prefill($field, $applicant),
            ];
        }

        return [
            'id' => $document->id,
            'name' => $document->name,
            'status' => $document->status->value,
            'body' => $document->body,
            'fields' => $fields,
        ];
    }

    /**
     * Completes the document: stores uploads, seals the values, renders the PDF
     * and, when it was the applicant's last open document, fires
     * `documents_completed`.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, UploadedFile>  $files
     */
    public function complete(
        ApplicantDocument $document,
        array $values,
        array $files,
        ?string $ip,
        ?string $userAgent,
    ): ApplicantDocument {
        $directory = 'applicant-documents/'.$document->id;

        try {
            $document = DB::transaction(function () use ($document, $values, $files, $ip, $userAgent, $directory) {
                $document = ApplicantDocument::query()->lockForUpdate()->findOrFail($document->id);

                if ($document->status === DocumentStatus::Completed) {
                    throw new ConflictHttpException('This document is already completed.');
                }

                $stored = $this->storedValues($document, $values, $files, $directory);

                $document->forceFill([
                    'values' => $stored,
                    'signer_ip' => $ip,
                    'signer_user_agent' => $userAgent,
                    'completed_at' => now(),
                    'content_hash' => hash('sha256', $document->body.json_encode($stored)),
                ]);

                $applicant = $document->applicant()->firstOrFail();

                $pdf = Pdf::loadHTML($this->renderHtml($document, $applicant))->output();
                Storage::disk(self::DISK)->put($directory.'/signed.pdf', $pdf);

                $document->forceFill([
                    'pdf_path' => $directory.'/signed.pdf',
                    'status' => DocumentStatus::Completed,
                ])->save();

                ApplicantTimeline::record($applicant, 'document_completed', [
                    'document_id' => $document->id,
                    'name' => $document->name,
                ], 'applicant');

                return $document;
            });
        } catch (\Throwable $e) {
            if (! $e instanceof ConflictHttpException) {
                Storage::disk(self::DISK)->deleteDirectory($directory);
            }

            throw $e;
        }

        $applicant = $document->applicant()->firstOrFail();

        if (! $applicant->documents()->where('status', '!=', DocumentStatus::Completed->value)->exists()) {
            app(AutomationEngine::class)->fire($applicant, 'documents_completed');
        }

        return $document;
    }

    /**
     * The HTML that becomes the PDF: the document body with every field filled
     * in (SSN masked) and an audit block. Exposed so it can be inspected.
     */
    public function renderHtml(ApplicantDocument $document, Applicant $applicant): string
    {
        $values = $document->values ?? [];
        $fields = collect($document->fields ?? [])->keyBy('key');

        $body = preg_replace_callback(
            '/\[\[field:([a-z][a-z0-9_]*)\]\]/',
            fn (array $match) => $this->renderField($fields->get($match[1]), $values[$match[1]] ?? null),
            $document->body,
        );

        return view('pdf.applicant-document', [
            'title' => $document->name,
            'body' => $body,
            'documentId' => $document->id,
            'signerName' => $applicant->fullName(),
            'signerEmail' => $applicant->email,
            'completedAt' => $document->completed_at?->copy()->utc()->format('Y-m-d H:i:s').' UTC',
            'ip' => $document->signer_ip,
            'userAgent' => $document->signer_user_agent,
            'contentHash' => $document->content_hash,
        ])->render();
    }

    public static function normalizeSsn(string $value): string
    {
        $digits = preg_replace('/[\s-]/', '', $value);

        return substr($digits, 0, 3).'-'.substr($digits, 3, 2).'-'.substr($digits, 5);
    }

    public static function isValidSsn(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^[\d\s-]+$/', $value)) {
            return false;
        }

        $digits = preg_replace('/[\s-]/', '', $value);

        if (! preg_match('/^\d{9}$/', $digits)) {
            return false;
        }

        if (preg_match('/^(\d)\1{8}$/', $digits)) {
            return false;
        }

        return ! (str_starts_with($digits, '000') || str_starts_with($digits, '666') || $digits[0] === '9');
    }

    public static function maskSsn(string $ssn): string
    {
        return '***-**-'.substr(preg_replace('/\D/', '', $ssn), -4);
    }

    public static function isValidPngDataUrl(mixed $value): bool
    {
        if (! is_string($value) || ! str_starts_with($value, self::PNG_PREFIX)) {
            return false;
        }

        $encoded = substr($value, strlen(self::PNG_PREFIX));

        // 4 base64 characters carry 3 bytes: reject before decoding anything huge.
        if (strlen($encoded) > (int) ceil(self::MAX_SIGNATURE_BYTES / 3) * 4 + 4) {
            return false;
        }

        $decoded = base64_decode($encoded, true);

        return $decoded !== false
            && strlen($decoded) <= self::MAX_SIGNATURE_BYTES
            && str_starts_with($decoded, self::PNG_MAGIC);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, UploadedFile>  $files
     * @return array<string, mixed>
     */
    private function storedValues(ApplicantDocument $document, array $values, array $files, string $directory): array
    {
        $stored = [];

        foreach ($document->fields ?? [] as $field) {
            $key = $field['key'];
            $type = DocumentFieldType::from($field['type']);

            $stored[$key] = match ($type) {
                DocumentFieldType::Text, DocumentFieldType::Date,
                DocumentFieldType::Initials, DocumentFieldType::Signature => $this->text($values[$key] ?? null),
                DocumentFieldType::Checkbox => filter_var($values[$key] ?? false, FILTER_VALIDATE_BOOLEAN),
                DocumentFieldType::Ssn => $this->ssn($values[$key] ?? null),
                DocumentFieldType::Upload => $this->upload($files[$key] ?? null, $key, $directory),
            };
        }

        return $stored;
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    private function ssn(mixed $value): ?string
    {
        $value = $this->text($value);

        return $value === null ? null : self::normalizeSsn($value);
    }

    /**
     * @return array{path:string,name:string,mime:string,size:int}|null
     */
    private function upload(?UploadedFile $file, string $key, string $directory): ?array
    {
        if ($file === null) {
            return null;
        }

        $extension = $file->extension() ?: 'bin';
        $path = Storage::disk(self::DISK)->putFileAs($directory, $file, $key.'.'.$extension);

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
        ];
    }

    private function renderField(?array $field, mixed $value): string
    {
        if ($field === null) {
            return '';
        }

        $type = DocumentFieldType::tryFrom((string) $field['type']);

        $html = match ($type) {
            DocumentFieldType::Checkbox => $value === true ? '&#9745;' : '&#9744;',
            DocumentFieldType::Initials, DocumentFieldType::Signature => $this->image($value, $type->value),
            DocumentFieldType::Ssn => is_string($value) ? e(self::maskSsn($value)) : '',
            DocumentFieldType::Upload => is_array($value) ? 'Attached: '.e((string) ($value['name'] ?? '')) : '',
            default => is_string($value) ? e($value) : '',
        };

        return '<span class="field field-'.e((string) $field['type']).'">'.($html === '' ? '&nbsp;' : $html).'</span>';
    }

    private function image(mixed $value, string $class): string
    {
        if (! self::isValidPngDataUrl($value)) {
            return '';
        }

        return '<img class="'.$class.'" src="'.$value.'" alt="'.$class.'">';
    }

    /**
     * What the portal shows for a completed field.
     */
    private function completedValue(?DocumentFieldType $type, mixed $stored): mixed
    {
        return match ($type) {
            DocumentFieldType::Ssn => is_string($stored) ? self::maskSsn($stored) : null,
            DocumentFieldType::Upload => is_array($stored) ? ['name' => $stored['name'] ?? null] : null,
            default => $stored,
        };
    }

    private function prefill(array $field, Applicant $applicant): ?string
    {
        return match ($field['prefill'] ?? null) {
            'first_name' => $applicant->first_name,
            'last_name' => $applicant->last_name,
            'full_name' => $applicant->fullName(),
            'email' => $applicant->email,
            'phone' => $applicant->phone,
            'today' => $field['type'] === DocumentFieldType::Date->value
                ? now()->format('Y-m-d')
                : now()->format('F j, Y'),
            default => null,
        };
    }
}
