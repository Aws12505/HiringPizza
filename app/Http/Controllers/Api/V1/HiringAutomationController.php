<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\SyncHiringAutomationsRequest;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Services\Hiring\HiringAutomationService;
use Illuminate\Http\JsonResponse;

class HiringAutomationController extends Controller
{
    public function __construct(private readonly HiringAutomationService $automations) {}

    /**
     * Replaces the stage's automations with the submitted list (the request
     * already 404s a stage that is not in the workflow).
     */
    public function sync(SyncHiringAutomationsRequest $request, HiringWorkflow $workflow, HiringWorkflowStage $stage): JsonResponse
    {
        $stage = $this->automations->sync($stage, $request->input('automations'));

        return response()->json(['data' => $stage]);
    }
}
