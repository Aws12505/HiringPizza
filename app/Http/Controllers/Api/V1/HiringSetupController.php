<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Hiring\HiringWorkflowService;
use Illuminate\Http\JsonResponse;

class HiringSetupController extends Controller
{
    public function __construct(private readonly HiringWorkflowService $service) {}

    public function catalog(): JsonResponse
    {
        return response()->json(['data' => $this->service->catalog()]);
    }
}
