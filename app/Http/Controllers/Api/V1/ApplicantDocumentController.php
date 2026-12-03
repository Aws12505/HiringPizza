<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentFieldType;
use App\Enums\DocumentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\DocumentSendRequest;
use App\Models\ApplicantDocument;
use App\Services\Hiring\ApplicantDocumentService;
use App\Services\Hiring\ApplicantMailer;
use App\Services\Hiring\DocumentSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplicantDocumentController extends Controller
{
    public function __construct(
        private readonly ApplicantDocumentService $documents,
        private readonly ApplicantMailer $mailer,
    ) {}

    /**
     * Sends document templates to the applicant. Templates already out are not duplicated.
     */
    public function send(DocumentSendRequest $request, string $storeId, int $applicant): JsonResponse
    {
        $applicant = $request->applicant();
        $documents = $this->documents->send($applicant, $request->validated('document_template_ids'), Auth::id());

        // Staff sent something new: tell the applicant where to sign it.
        if ($documents->contains(fn (ApplicantDocument $document) => $document->wasRecentlyCreated)) {
            $this->mailer->sendRaw(
                $applicant,
                'Documents to sign for {{opening}}',
                '<p>Hi {{first_name}},</p><p>You have documents to fill out and sign for {{opening}}.</p>'
                    .'<p><a href="{{portal_link}}">Open my documents</a></p>',
                Auth::id(),
            );
        }

        return response()->json(['data' => $documents->map(fn (ApplicantDocument $document) => [
            'id' => $document->id,
            'document_template_id' => $document->document_template_id,
            'name' => $document->name,
            'status' => $document->status->value,
            'viewed_at' => $document->viewed_at,
            'completed_at' => $document->completed_at,
            'created_at' => $document->created_at,
        ])->values()], 201);
    }

    /**
     * The signed PDF of a completed document (private disk).
     */
    public function pdf(string $storeId, int $applicant, int $document): StreamedResponse|JsonResponse
    {
        $document = $this->completedDocument($storeId, $applicant, $document);

        if ($document === null || ! $this->exists($document->pdf_path)) {
            return $this->notFound();
        }

        return Storage::disk(DocumentSigningService::DISK)->response(
            $document->pdf_path,
            (Str::slug($document->name) ?: 'document').'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    /**
     * A file the applicant uploaded into one of the document's upload fields.
     */
    public function file(string $storeId, int $applicant, int $document, string $key): StreamedResponse|JsonResponse
    {
        $document = $this->completedDocument($storeId, $applicant, $document);

        if ($document === null) {
            return $this->notFound();
        }

        $isUpload = collect($document->fields ?? [])
            ->contains(fn (array $field) => $field['key'] === $key && $field['type'] === DocumentFieldType::Upload->value);
        $file = $isUpload ? ($document->values[$key] ?? null) : null;

        if (! is_array($file) || ! $this->exists($file['path'] ?? null)
            || ! str_starts_with($file['path'], 'applicant-documents/'.$document->id.'/')) {
            return $this->notFound();
        }

        return Storage::disk(DocumentSigningService::DISK)->download(
            $file['path'],
            $file['name'] ?? basename($file['path']),
            ['Content-Type' => $file['mime'] ?? 'application/octet-stream'],
        );
    }

    private function completedDocument(string $storeId, int $applicantId, int $documentId): ?ApplicantDocument
    {
        $applicant = $this->documents->applicantInStore($storeId, $applicantId);

        if ($applicant === null) {
            return null;
        }

        return $applicant->documents()
            ->whereKey($documentId)
            ->where('status', DocumentStatus::Completed->value)
            ->first();
    }

    private function exists(?string $path): bool
    {
        return $path !== null && Storage::disk(DocumentSigningService::DISK)->exists($path);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found'], 404);
    }
}
