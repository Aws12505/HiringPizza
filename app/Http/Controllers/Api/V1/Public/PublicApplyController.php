<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Public\PublicApplyRequest;
use App\Services\Hiring\PortalToken;
use App\Services\Hiring\PublicApplyService;
use Illuminate\Http\JsonResponse;

class PublicApplyController extends Controller
{
    public function __construct(private readonly PublicApplyService $service) {}

    /**
     * The apply page's content: only an opening that is taking applications.
     */
    public function opening(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->service->openingPayload($this->service->findOpen($slug))]);
    }

    /**
     * Takes an application and returns the applicant's secret portal link.
     */
    public function apply(PublicApplyRequest $request, string $slug): JsonResponse
    {
        if ($request->isHoneypot()) {
            return response()->json(['data' => ['portal_url' => $this->service->fakePortalUrl()]], 201);
        }

        $applicant = $this->service->apply(
            $request->opening(),
            $request->validated(),
            $request->answerFiles(),
            $request->file('resume'),
        );

        return response()->json(['data' => ['portal_url' => PortalToken::url($applicant)]], 201);
    }
}
