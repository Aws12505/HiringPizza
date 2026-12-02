<?php

namespace App\Services\Hiring;

use App\Enums\AutomationTrigger;
use App\Models\HiringWorkflowStage;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the automations of one stage with the list the editor sends: keep
 * by id, create the new ones, delete the ones left out.
 */
class HiringAutomationService
{
    /**
     * @param  array<int, array<string, mixed>>  $automations  validated by SyncHiringAutomationsRequest
     */
    public function sync(HiringWorkflowStage $stage, array $automations): HiringWorkflowStage
    {
        DB::transaction(function () use ($stage, $automations) {
            $keepIds = collect($automations)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            $stage->automations()->whereNotIn('id', $keepIds)->delete();

            foreach (array_values($automations) as $position => $item) {
                $idle = $item['trigger'] === AutomationTrigger::Idle->value;

                $attributes = [
                    'name' => ($item['name'] ?? null) ?: null,
                    'trigger' => $item['trigger'],
                    'conditions' => $this->conditions($item['conditions'] ?? null),
                    'actions' => array_map([$this, 'action'], $item['actions']),
                    'delay_minutes' => $idle ? 0 : (int) ($item['delay_minutes'] ?? 0),
                    'idle_hours' => $idle ? (int) $item['idle_hours'] : null,
                    'is_active' => (bool) ($item['is_active'] ?? true),
                    'position' => $position,
                ];

                if (! empty($item['id'])) {
                    $stage->automations()->whereKey($item['id'])->firstOrFail()->update($attributes);
                } else {
                    $stage->automations()->create($attributes);
                }
            }
        });

        return $stage->load('automations');
    }

    private function conditions(?array $conditions): ?array
    {
        $rules = collect($conditions['rules'] ?? [])
            ->map(fn (array $rule) => array_filter([
                'field' => $rule['field'],
                'op' => $rule['op'],
                'value' => $rule['value'] ?? null,
            ], fn ($value, $key) => $key !== 'value' || $value !== null, ARRAY_FILTER_USE_BOTH))
            ->values()
            ->all();

        if ($rules === []) {
            return null;
        }

        return ['match' => $conditions['match'] ?? 'all', 'rules' => $rules];
    }

    /**
     * Keeps only the parameters of the action's own type.
     */
    private function action(array $action): array
    {
        return match ($action['type']) {
            'move_to_stage' => ['type' => 'move_to_stage', 'stage_id' => (int) $action['stage_id']],
            'reject' => ['type' => 'reject', 'reason' => trim((string) ($action['reason'] ?? '')) ?: 'Rejected by automation'],
            'send_email' => ['type' => 'send_email', 'message_template_id' => (int) $action['message_template_id']],
            'notify_roles' => [
                'type' => 'notify_roles',
                'roles' => array_values(array_map('trim', $action['roles'])),
                'title' => (string) ($action['title'] ?? ''),
                'body' => (string) ($action['body'] ?? ''),
            ],
            'assign_owner' => ['type' => 'assign_owner', 'user_id' => (int) $action['user_id']],
            'send_documents' => [
                'type' => 'send_documents',
                'document_template_ids' => array_values(array_map('intval', $action['document_template_ids'])),
            ],
        };
    }
}
