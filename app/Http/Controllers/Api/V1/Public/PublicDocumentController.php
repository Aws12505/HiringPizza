<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\ApplicantStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Public\PublicDocumentSubmitRequest;
use App\Services\Hiring\DocumentSigningService;
use App\Services\Hiring\PortalToken;
use Illuminate\Http\JsonResponse;

class PublicDocumentController extends Controller
{
    public function __construct(private readonly DocumentSigningService $signing) {}

    /**
     * The first open of a document marks it viewed.
     */
    public function show(string $token, int $document): JsonResponse
    {
        $applicant = PortalToken::find($token);
        $document = $applicant?->documents()->whereKey($document)->first();

        if ($document === null) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if ($applicant->status !== ApplicantStatus::Active) {
            return response()->json(['message' => 'This application is closed.'], 409);
        }

        $this->signing->markViewed($document);

        return response()->json(['data' => $this->signing->present($document->refresh(), $applicant)]);
    }

    public function submit(PublicDocumentSubmitRequest $request, string $token, int $document): JsonResponse
    {
        $completed = $this->signing->complete(
            $request->document(),
            $request->validated('values', []),
            $request->file('files', []),
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['data' => $this->signing->present($completed, $request->applicant())]);
    }
}
