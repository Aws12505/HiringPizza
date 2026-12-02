<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\QuestionType;
use App\Enums\StageType;
use App\Models\HiringWorkflow;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create and update share the same body: the whole workflow with its stages.
 * Stage `id` is only meaningful on update (keeps that stage); the order of the
 * array is the pipeline order.
 */
class HiringWorkflowSaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workflow = $this->route('workflow');

        $stageId = $workflow instanceof HiringWorkflow
            ? ['nullable', 'integer', Rule::exists('hiring_workflow_stages', 'id')->where('hiring_workflow_id', $workflow->id)]
            : ['prohibited'];

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],

            'stages' => ['required', 'array', 'min:3'],
            'stages.*.id' => $stageId,
            'stages.*.name' => ['required', 'string', 'max:255'],
            'stages.*.type' => ['required', Rule::enum(StageType::class)],
            'stages.*.settings' => ['nullable', 'array'],

            // collect
            'stages.*.settings.questions' => ['nullable', 'array'],
            'stages.*.settings.questions.*.key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'stages.*.settings.questions.*.label' => ['required', 'string', 'max:255'],
            'stages.*.settings.questions.*.type' => ['required', Rule::enum(QuestionType::class)],
            'stages.*.settings.questions.*.required' => ['sometimes', 'boolean'],
            'stages.*.settings.questions.*.options' => ['nullable', 'array'],
            'stages.*.settings.questions.*.options.*' => ['required', 'string', 'max:255'],
            'stages.*.settings.questions.*.help' => ['nullable', 'string', 'max:500'],

            // interview
            'stages.*.settings.location' => ['nullable', 'string', 'max:255'],
            'stages.*.settings.min_notice_hours' => ['nullable', 'integer', 'min:0'],

            // documents
            'stages.*.settings.document_template_ids' => ['nullable', 'array'],
            'stages.*.settings.document_template_ids.*' => ['integer', 'exists:document_templates,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'stages.min' => 'A workflow needs at least 3 stages: the collect stage, hired and rejected.',
            'stages.*.settings.questions.*.key.regex' => 'A question key must be snake_case: lowercase letters, digits and underscores, starting with a letter.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $stages = $this->input('stages');

                if (! is_array($stages) || $stages === [] || $validator->errors()->has('stages')) {
                    return;
                }

                $stages = array_values($stages);
                $errors = $validator->errors();
                $types = array_map(fn ($stage) => is_array($stage) ? ($stage['type'] ?? null) : null, $stages);

                if ($types[0] !== StageType::Collect->value) {
                    $errors->add('stages.0.type', 'The first stage must be a collect stage.');
                }

                foreach ([StageType::Hired, StageType::Rejected] as $final) {
                    if (count(array_keys($types, $final->value, true)) !== 1) {
                        $errors->add('stages', "A workflow needs exactly one {$final->value} stage.");
                    }
                }

                $ids = array_filter(array_map(fn ($stage) => is_array($stage) ? ($stage['id'] ?? null) : null, $stages));
                if (count($ids) !== count(array_unique($ids))) {
                    $errors->add('stages', 'A stage can only appear once.');
                }

                // Answers are stored by key per applicant, so keys are unique
                // across the whole workflow, not just within one stage.
                $seen = [];
                foreach ($stages as $i => $stage) {
                    if (! is_array($stage) || ($stage['type'] ?? null) !== StageType::Collect->value) {
                        continue;
                    }

                    foreach ((array) ($stage['settings']['questions'] ?? []) as $q => $question) {
                        if (! is_array($question)) {
                            continue;
                        }

                        $key = $question['key'] ?? null;
                        if (is_string($key) && $key !== '') {
                            if (isset($seen[$key])) {
                                $errors->add("stages.{$i}.settings.questions.{$q}.key", "The question key \"{$key}\" is used twice.");
                            }
                            $seen[$key] = true;
                        }

                        $type = $question['type'] ?? null;
                        $needsOptions = in_array($type, [QuestionType::Select->value, QuestionType::Multiselect->value], true);
                        if ($needsOptions && empty($question['options'])) {
                            $errors->add("stages.{$i}.settings.questions.{$q}.options", 'A select question needs at least one option.');
                        }
                    }
                }
            },
        ];
    }
}
