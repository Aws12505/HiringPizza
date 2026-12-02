<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\DocumentTemplateRequest;
use App\Models\DocumentTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class DocumentTemplateController extends Controller
{
    public function store(DocumentTemplateRequest $request): JsonResponse
    {
        $template = DocumentTemplate::query()->create($request->payload());

        return response()->json(['data' => $template], 201);
    }

    public function update(DocumentTemplateRequest $request, int $template): JsonResponse
    {
        $template = DocumentTemplate::query()->find($template);

        if ($template === null) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $template->update($request->payload());

        return response()->json(['data' => $template->refresh()]);
    }

    /**
     * Documents already sent keep their own snapshot; their template link just clears.
     */
    public function destroy(int $template): JsonResponse|Response
    {
        $template = DocumentTemplate::query()->find($template);

        if ($template === null) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $template->delete();

        return response()->noContent();
    }
}
