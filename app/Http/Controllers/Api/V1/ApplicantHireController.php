<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\ApplicantHireRequest;
use App\Services\Hiring\ApplicantHireService;
use Illuminate\Http\JsonResponse;

class ApplicantHireController extends Controller
{
    public function __construct(private readonly ApplicantHireService $hires) {}

    /**
     * Creates the Employee from the payload, links it to the applicant and moves
     * the applicant to the workflow's hired stage.
     */
    public function hire(ApplicantHireRequest $request, string $storeId, int $applicant): JsonResponse
    {
        $result = $this->hires->hire($request->applicant(), $request->validated(), $request);

        return response()->json(['data' => $result], 201);
    }
}
