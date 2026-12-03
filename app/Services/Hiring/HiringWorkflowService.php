<?php

namespace App\Services\Hiring;

use App\Enums\QuestionType;
use App\Enums\StageType;
use App\Models\DocumentTemplate;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Models\MessageTemplate;
use App\Models\Position;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HiringWorkflowService
{
    /**
     * Everything the setup screens and the opening form need in one call.
     *
     * @return array<string, mixed>
     */
    public function catalog(): array
    {
        return [
            'workflows' => HiringWorkflow::query()
                ->withCount('openings')
                ->with(['stages' => fn ($q) => $q->withCount('applicants'), 'stages.automations'])
                ->orderBy('name')->orderBy('id')
                ->get(),
            'message_templates' => MessageTemplate::query()
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name', 'subject', 'body']),
            'document_templates' => DocumentTemplate::query()
                ->with('fieldRows')
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name', 'body']),
            'positions' => Position::query()
                ->orderBy('label')->orderBy('id')
                ->get(['id', 'label']),
            // Who an applicant can be given to (owner); names only.
            'users' => User::query()
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name']),
        ];
    }

    public function create(array $data): HiringWorkflow
    {
        $workflow = DB::transaction(function () use ($data) {
            $workflow = HiringWorkflow::query()->create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            foreach ($this->ordered($data['stages']) as $index => $stage) {
                $workflow->stages()->create($this->stageAttributes($stage, $index));
            }

            return $workflow;
        });

        return $this->loaded($workflow);
    }

    /**
     * Replaces the stages: kept by id, new ones created, missing ones deleted
     * (only when nobody is on them). Positions follow the array order.
     */
    public function update(HiringWorkflow $workflow, array $data): HiringWorkflow
    {
        DB::transaction(function () use ($workflow, $data) {
            $workflow->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? $workflow->is_active,
            ]);

            $stages = $this->ordered($data['stages']);
            $existing = $workflow->stages()->withCount('applicants')->get()->keyBy('id');
            $keptIds = collect($stages)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            foreach ($existing as $id => $stage) {
                if (! in_array($id, $keptIds, true) && $stage->applicants_count > 0) {
                    throw ValidationException::withMessages([
                        'stages' => "The stage \"{$stage->name}\" still has applicants. Move them to another stage first.",
                    ]);
                }
            }

            foreach ($stages as $stage) {
                $current = $existing->get((int) ($stage['id'] ?? 0));

                if ($current && $current->applicants_count > 0 && $this->changesFinality($current, $stage)) {
                    throw ValidationException::withMessages([
                        'stages' => "The stage \"{$current->name}\" has applicants, so it cannot become or stop being a hired or rejected stage.",
                    ]);
                }
            }

            $workflow->stages()->whereNotIn('id', $keptIds)->delete();

            foreach ($stages as $index => $stage) {
                $attributes = $this->stageAttributes($stage, $index);

                $current = $existing->get((int) ($stage['id'] ?? 0));
                $current
                    ? $current->update($attributes)
                    : $workflow->stages()->create($attributes);
            }
        });

        return $this->loaded($workflow);
    }

    /**
     * @return bool false when the workflow is still used by an opening (nothing is deleted)
     */
    public function delete(HiringWorkflow $workflow): bool
    {
        return DB::transaction(function () use ($workflow) {
            if ($workflow->openings()->exists()) {
                return false;
            }

            $workflow->delete();

            return true;
        });
    }

    /**
     * validated() builds nested arrays rule by rule, so stages that have an
     * `id` come out before the ones without. The request order is the key order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ordered(array $stages): array
    {
        ksort($stages);

        return array_values($stages);
    }

    private function loaded(HiringWorkflow $workflow): HiringWorkflow
    {
        return $workflow->load(['stages' => fn ($q) => $q->withCount('applicants'), 'stages.automations'])
            ->loadCount('openings');
    }

    private function changesFinality(HiringWorkflowStage $current, array $stage): bool
    {
        $final = [StageType::Hired->value, StageType::Rejected->value];

        return $current->type->value !== $stage['type']
            && (in_array($current->type->value, $final, true) || in_array($stage['type'], $final, true));
    }

    /**
     * @return array{position: int, name: string, type: string, settings: array}
     */
    private function stageAttributes(array $stage, int $index): array
    {
        return [
            'position' => $index + 1,
            'name' => $stage['name'],
            'type' => $stage['type'],
            'settings' => $this->settings(StageType::from($stage['type']), (array) ($stage['settings'] ?? [])),
        ];
    }

    /**
     * Keeps only what the stage type uses, in the shapes the portal and the
     * automation engine read.
     */
    private function settings(StageType $type, array $settings): array
    {
        return match ($type) {
            StageType::Collect => ['questions' => array_values(array_map(fn (array $question) => [
                'key' => $question['key'],
                'label' => $question['label'],
                'type' => $question['type'],
                'required' => (bool) ($question['required'] ?? false),
                'options' => in_array($question['type'], [QuestionType::Select->value, QuestionType::Multiselect->value], true)
                    ? array_values($question['options'] ?? [])
                    : [],
                'help' => $question['help'] ?? null,
            ], (array) ($settings['questions'] ?? [])))],
            StageType::Interview => [
                'location' => $settings['location'] ?? null,
                'min_notice_hours' => (int) ($settings['min_notice_hours'] ?? 0),
            ],
            StageType::Documents => [
                'document_template_ids' => array_values(array_map('intval', (array) ($settings['document_template_ids'] ?? []))),
            ],
            default => [],
        };
    }
}
