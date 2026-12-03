<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\HiringWorkflowSaveRequest;
use App\Models\HiringWorkflow;
use App\Services\Hiring\HiringWorkflowService;
use Illuminate\Http\JsonResponse;

class HiringWorkflowController extends Controller
{
    public function __construct(private readonly HiringWorkflowService $service) {}

    public function store(HiringWorkflowSaveRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->create($request->validated())], 201);
    }

    public function update(HiringWorkflowSaveRequest $request, HiringWorkflow $workflow): JsonResponse
    {
        return response()->json(['data' => $this->service->update($workflow, $request->validated())]);
    }

    public function destroy(HiringWorkflow $workflow): JsonResponse
    {
        if (! $this->service->delete($workflow)) {
            return response()->json(['message' => 'This workflow is used by job openings and cannot be deleted.'], 409);
        }

        return response()->json(null, 204);
    }
}
