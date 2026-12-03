<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\AutomationTrigger;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Services\Hiring\AutomationConditions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The full automation list of one stage. Shapes are in docs/hiring-workflow.md
 * section 1; the per-action parameters are checked in withValidator() because
 * they depend on the action's type.
 */
class SyncHiringAutomationsRequest extends FormRequest
{
    public const ACTION_TYPES = ['move_to_stage', 'reject', 'send_email', 'notify_roles', 'assign_owner', 'send_documents'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        /** @var HiringWorkflow $workflow */
        $workflow = $this->route('workflow');
        /** @var HiringWorkflowStage $stage */
        $stage = $this->route('stage');

        if ($stage->hiring_workflow_id !== $workflow->id) {
            abort(404, 'Not found');
        }
    }

    public function rules(): array
    {
        /** @var HiringWorkflowStage $stage */
        $stage = $this->route('stage');

        return [
            'automations' => ['present', 'array', 'max:50'],
            'automations.*' => ['array'],
            'automations.*.id' => [
                'nullable', 'integer',
                Rule::exists('hiring_automations', 'id')->where('hiring_workflow_stage_id', $stage->id),
            ],
            'automations.*.name' => ['nullable', 'string', 'max:150'],
            'automations.*.trigger' => ['required', Rule::enum(AutomationTrigger::class)],
            'automations.*.conditions' => ['nullable', 'array'],
            'automations.*.conditions.match' => ['nullable', Rule::in(['all', 'any'])],
            'automations.*.conditions.rules' => ['nullable', 'array', 'max:20'],
            'automations.*.conditions.rules.*' => ['array'],
            'automations.*.conditions.rules.*.field' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! AutomationConditions::isValidField($value)) {
                    $fail('The condition field must be answers.<key>, email, phone, source or days_in_stage.');
                }
            }],
            'automations.*.conditions.rules.*.op' => ['required', Rule::in(AutomationConditions::OPERATORS)],
            'automations.*.conditions.rules.*.value' => ['nullable'],
            'automations.*.actions' => ['required', 'array', 'min:1', 'max:20'],
            'automations.*.actions.*' => ['array'],
            'automations.*.actions.*.type' => ['required', Rule::in(self::ACTION_TYPES)],
            'automations.*.delay_minutes' => ['nullable', 'integer', 'min:0', 'max:43200'],
            'automations.*.idle_hours' => ['nullable', 'integer', 'min:1', 'max:2160'],
            'automations.*.is_active' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var HiringWorkflow $workflow */
            $workflow = $this->route('workflow');

            foreach ((array) $this->input('automations', []) as $i => $automation) {
                if (($automation['trigger'] ?? null) === AutomationTrigger::Idle->value && empty($automation['idle_hours'])) {
                    $validator->errors()->add("automations.$i.idle_hours", 'Idle automations need idle_hours.');
                }

                foreach ((array) ($automation['conditions']['rules'] ?? []) as $r => $rule) {
                    $this->checkRule($validator, "automations.$i.conditions.rules.$r", $rule);
                }

                foreach ((array) $automation['actions'] as $a => $action) {
                    $this->checkAction($validator, "automations.$i.actions.$a", $action, $workflow);
                }
            }
        });
    }

    private function checkRule(Validator $validator, string $path, array $rule): void
    {
        $op = $rule['op'];
        $value = $rule['value'] ?? null;

        if (in_array($op, ['is_empty', 'not_empty'], true)) {
            return;
        }

        if ($op === 'in') {
            if (! is_array($value) || $value === []) {
                $validator->errors()->add("$path.value", 'The "in" operator needs a non-empty list of values.');
            }

            return;
        }

        if (! is_scalar($value) || $value === '') {
            $validator->errors()->add("$path.value", 'This condition needs a value.');
        } elseif (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && ! is_numeric($value)) {
            $validator->errors()->add("$path.value", 'This condition needs a number.');
        }
    }

    private function rowExists(string $table, mixed $id, array $where = []): bool
    {
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return false;
        }

        return DB::table($table)->where('id', $id)->where($where)->exists();
    }

    private function checkAction(Validator $validator, string $path, array $action, HiringWorkflow $workflow): void
    {
        switch ($action['type']) {
            case 'move_to_stage':
                if (! $this->rowExists('hiring_workflow_stages', $action['stage_id'] ?? null, ['hiring_workflow_id' => $workflow->id])) {
                    $validator->errors()->add("$path.stage_id", 'The stage must belong to this workflow.');
                }
                break;

            case 'reject':
                $reason = $action['reason'] ?? null;
                if ($reason !== null && (! is_string($reason) || mb_strlen($reason) > 500)) {
                    $validator->errors()->add("$path.reason", 'The reason must be text of at most 500 characters.');
                }
                break;

            case 'send_email':
                if (! $this->rowExists('message_templates', $action['message_template_id'] ?? null)) {
                    $validator->errors()->add("$path.message_template_id", 'The message template does not exist.');
                }
                break;

            case 'notify_roles':
                $roles = $action['roles'] ?? null;
                if (! is_array($roles) || $roles === [] || collect($roles)->contains(fn ($role) => ! is_string($role) || trim($role) === '')) {
                    $validator->errors()->add("$path.roles", 'Pick at least one role.');
                }
                foreach (['title' => 200, 'body' => 1000] as $key => $max) {
                    if (isset($action[$key]) && (! is_string($action[$key]) || mb_strlen($action[$key]) > $max)) {
                        $validator->errors()->add("$path.$key", "The $key must be text of at most $max characters.");
                    }
                }
                break;

            case 'assign_owner':
                if (! $this->rowExists('users', $action['user_id'] ?? null)) {
                    $validator->errors()->add("$path.user_id", 'The user does not exist.');
                }
                break;

            case 'send_documents':
                $ids = $action['document_template_ids'] ?? null;
                if (! is_array($ids) || $ids === []
                    || collect($ids)->contains(fn ($id) => ! $this->rowExists('document_templates', $id))) {
                    $validator->errors()->add("$path.document_template_ids", 'Pick at least one existing document template.');
                }
                break;
        }
    }
}
