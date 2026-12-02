<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\ApplicantStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Public\PublicAnswersRequest;
use App\Services\Hiring\PublicApplyService;
use Illuminate\Http\JsonResponse;

class PublicApplicantController extends Controller
{
    public function __construct(private readonly PublicApplyService $service) {}

    public function show(string $token): JsonResponse
    {
        $applicant = $this->service->findByToken($token);

        return response()->json(['data' => $this->service->portalPayload($applicant)]);
    }

    public function answers(PublicAnswersRequest $request, string $token): JsonResponse
    {
        $applicant = $this->service->submitAnswers($request->applicant(), $request->validated(), $request->answerFiles());

        return response()->json(['data' => $this->service->portalPayload($applicant)]);
    }

    public function withdraw(string $token): JsonResponse
    {
        $applicant = $this->service->findByToken($token);

        if ($applicant->status !== ApplicantStatus::Active) {
            return response()->json(['message' => 'This application can no longer be withdrawn.'], 409);
        }

        return response()->json(['data' => $this->service->portalPayload($this->service->withdraw($applicant))]);
    }
}
