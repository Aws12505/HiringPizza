<?php

namespace App\Models;

use App\Enums\AutomationTrigger;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * `conditions` and `actions` are virtual attributes (not columns):
 * conditions is null or {match, rules: [{field, op, value?}]}, actions is a
 * list shaped by each action's type. Reading builds them from the child rows;
 * writing (create, update, forceFill) keeps them pending and writes the rows
 * when the model is saved, replacing what was there.
 */
class HiringAutomation extends Model
{
    protected $table = 'hiring_automations';

    protected $guarded = [];

    protected $with = ['conditionRows.values', 'actionRows.roles', 'actionRows.documents'];

    protected $hidden = ['condition_match', 'conditionRows', 'actionRows'];

    protected $appends = ['conditions', 'actions'];

    /** @var array{conditions?: array|null, actions?: array} */
    private array $pending = [];

    protected static function booted(): void
    {
        static::saved(fn (self $automation) => $automation->writePending());
    }

    protected function casts(): array
    {
        return [
            'trigger' => AutomationTrigger::class,
            'delay_minutes' => 'integer',
            'idle_hours' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected function conditions(): Attribute
    {
        return Attribute::make(
            get: fn () => array_key_exists('conditions', $this->pending) ? $this->pending['conditions'] : $this->readConditions(),
            set: function (?array $conditions) {
                $this->pending['conditions'] = $conditions;

                return ['condition_match' => ($conditions['rules'] ?? []) === [] ? null : ($conditions['match'] ?? 'all')];
            },
        );
    }

    protected function actions(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pending['actions'] ?? $this->readActions(),
            set: function (?array $actions) {
                $this->pending['actions'] = (array) $actions;

                return [];
            },
        );
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflowStage::class, 'hiring_workflow_stage_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(HiringAutomationRun::class);
    }

    public function conditionRows(): HasMany
    {
        return $this->hasMany(HiringAutomationCondition::class)->orderBy('position')->orderBy('id');
    }

    public function actionRows(): HasMany
    {
        return $this->hasMany(HiringAutomationAction::class)->orderBy('position')->orderBy('id');
    }

    private function readConditions(): ?array
    {
        if ($this->condition_match === null) {
            return null;
        }

        return [
            'match' => $this->condition_match,
            'rules' => $this->conditionRows->map(function (HiringAutomationCondition $row) {
                $value = match ($row->value_type) {
                    'string' => $row->value,
                    'int' => (int) $row->value,
                    'float' => (float) $row->value,
                    'bool' => $row->value === '1',
                    'list' => $row->values->pluck('value')->all(),
                    default => null,
                };

                return $value === null
                    ? ['field' => $row->field, 'op' => $row->op]
                    : ['field' => $row->field, 'op' => $row->op, 'value' => $value];
            })->all(),
        ];
    }

    private function readActions(): array
    {
        return $this->actionRows->map(fn (HiringAutomationAction $row) => match ($row->type) {
            'move_to_stage' => ['type' => $row->type, 'stage_id' => $row->stage_id],
            'reject' => ['type' => $row->type, 'reason' => $row->reason],
            'send_email' => ['type' => $row->type, 'message_template_id' => $row->message_template_id],
            'notify_roles' => [
                'type' => $row->type,
                'roles' => $row->roles->pluck('role')->all(),
                'title' => $row->title,
                'body' => $row->body,
            ],
            'assign_owner' => ['type' => $row->type, 'user_id' => $row->user_id],
            'send_documents' => [
                'type' => $row->type,
                'document_template_ids' => $row->documents->pluck('document_template_id')->map(fn ($id) => (int) $id)->all(),
            ],
            default => ['type' => $row->type],
        })->all();
    }

    /**
     * Replaces the condition rows and the action rows that were set since the
     * model was loaded (condition_match was set with the row itself).
     */
    private function writePending(): void
    {
        if ($this->pending === []) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        DB::transaction(function () use ($pending) {
            if (array_key_exists('conditions', $pending)) {
                $this->conditionRows()->delete();

                foreach (array_values((array) ($pending['conditions']['rules'] ?? [])) as $position => $rule) {
                    $this->writeRule($position, (array) $rule);
                }
            }

            if (array_key_exists('actions', $pending)) {
                $this->actionRows()->delete();

                foreach (array_values($pending['actions']) as $position => $action) {
                    $this->writeAction($position, (array) $action);
                }
            }
        });

        $this->unsetRelation('conditionRows')->unsetRelation('actionRows');
    }

    private function writeRule(int $position, array $rule): void
    {
        $value = $rule['value'] ?? null;

        $row = $this->conditionRows()->create([
            'position' => $position,
            'field' => $rule['field'],
            'op' => $rule['op'],
            'value' => is_array($value) || $value === null ? null : (is_bool($value) ? (int) $value : (string) $value),
            'value_type' => match (true) {
                $value === null => null,
                is_array($value) => 'list',
                is_bool($value) => 'bool',
                is_int($value) => 'int',
                is_float($value) => 'float',
                default => 'string',
            },
        ]);

        foreach (array_values((array) (is_array($value) ? $value : [])) as $index => $item) {
            $row->values()->create(['position' => $index, 'value' => (string) $item]);
        }
    }

    private function writeAction(int $position, array $action): void
    {
        $row = $this->actionRows()->create([
            'position' => $position,
            'type' => $action['type'] ?? '',
            'stage_id' => $action['stage_id'] ?? null,
            'message_template_id' => $action['message_template_id'] ?? null,
            'user_id' => $action['user_id'] ?? null,
            'reason' => $action['reason'] ?? null,
            'title' => $action['title'] ?? null,
            'body' => $action['body'] ?? null,
        ]);

        foreach (array_values((array) ($action['roles'] ?? [])) as $index => $role) {
            $row->roles()->create(['position' => $index, 'role' => $role]);
        }

        $ids = array_values(array_unique(array_map('intval', (array) ($action['document_template_ids'] ?? []))));

        foreach ($ids as $index => $id) {
            $row->documents()->create(['document_template_id' => $id, 'position' => $index]);
        }
    }
}
