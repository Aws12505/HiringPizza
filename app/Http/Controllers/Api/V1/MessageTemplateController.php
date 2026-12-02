<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\MessageTemplateRequest;
use App\Models\HiringAutomation;
use App\Models\MessageTemplate;
use App\Support\RichText;
use Illuminate\Http\JsonResponse;

class MessageTemplateController extends Controller
{
    public function store(MessageTemplateRequest $request): JsonResponse
    {
        $template = MessageTemplate::query()->create($this->attributes($request->validated()));

        return response()->json(['data' => $template], 201);
    }

    public function update(MessageTemplateRequest $request, MessageTemplate $template): JsonResponse
    {
        $template->update($this->attributes($request->validated()));

        return response()->json(['data' => $template->refresh()]);
    }

    /**
     * Refuses while an automation still sends this template.
     */
    public function destroy(MessageTemplate $template): JsonResponse
    {
        $usedBy = HiringAutomation::query()
            ->get(['id', 'name', 'actions'])
            ->filter(fn (HiringAutomation $automation) => collect($automation->actions)
                ->contains(fn (array $action) => ($action['type'] ?? null) === 'send_email'
                    && (int) ($action['message_template_id'] ?? 0) === $template->id));

        if ($usedBy->isNotEmpty()) {
            return response()->json([
                'message' => 'This template is used by an automation. Remove it from the automation first.',
                'automations' => $usedBy->map(fn (HiringAutomation $automation) => [
                    'id' => $automation->id,
                    'name' => $automation->name,
                ])->values(),
            ], 409);
        }

        $template->delete();

        return response()->json(null, 204);
    }

    private function attributes(array $validated): array
    {
        return [
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'body' => RichText::clean($validated['body']),
        ];
    }
}
