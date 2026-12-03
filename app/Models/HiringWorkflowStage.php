<?php

namespace App\Models;

use App\Enums\StageType;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * `settings` is a virtual attribute (not a column), shaped by the stage type:
 * collect {questions: [{key, label, type, required, options, help}]}, interview
 * {location, min_notice_hours}, documents {document_template_ids}, else [].
 * Reading builds it from the child rows; writing (create, update, forceFill)
 * keeps it pending and writes the rows when the model is saved, replacing what
 * was there.
 */
class HiringWorkflowStage extends Model
{
    protected $table = 'hiring_workflow_stages';

    protected $guarded = [];

    protected $with = ['questions.options', 'documentTemplates'];

    protected $hidden = ['location', 'min_notice_hours', 'questions', 'documentTemplates'];

    protected $appends = ['settings'];

    private ?array $pendingSettings = null;

    protected static function booted(): void
    {
        static::saved(fn (self $stage) => $stage->writeSettings());
    }

    protected function casts(): array
    {
        return [
            'type' => StageType::class,
            'position' => 'integer',
            'min_notice_hours' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected function settings(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingSettings ?? $this->readSettings(),
            set: function (?array $settings) {
                $this->pendingSettings = $settings ?? [];

                return [
                    'location' => $settings['location'] ?? null,
                    'min_notice_hours' => isset($settings['min_notice_hours']) ? (int) $settings['min_notice_hours'] : null,
                ];
            },
        );
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflow::class, 'hiring_workflow_id');
    }

    public function automations(): HasMany
    {
        return $this->hasMany(HiringAutomation::class)->orderBy('position')->orderBy('id');
    }

    public function applicants(): HasMany
    {
        return $this->hasMany(Applicant::class, 'hiring_workflow_stage_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(HiringStageQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function documentTemplates(): HasMany
    {
        return $this->hasMany(HiringStageDocumentTemplate::class)->orderBy('position');
    }

    private function readSettings(): array
    {
        return match ($this->type) {
            StageType::Collect => ['questions' => $this->questions->map(fn (HiringStageQuestion $question) => [
                'key' => $question->key,
                'label' => $question->label,
                'type' => $question->type,
                'required' => $question->required,
                'options' => $question->options->pluck('value')->all(),
                'help' => $question->help,
            ])->all()],
            StageType::Interview => [
                'location' => $this->location,
                'min_notice_hours' => $this->min_notice_hours,
            ],
            StageType::Documents => [
                'document_template_ids' => $this->documentTemplates->pluck('document_template_id')->map(fn ($id) => (int) $id)->all(),
            ],
            default => [],
        };
    }

    /**
     * Replaces the questions and the document templates with the pending
     * settings (location and min_notice_hours were set with the row itself).
     */
    private function writeSettings(): void
    {
        if ($this->pendingSettings === null) {
            return;
        }

        $settings = $this->pendingSettings;
        $this->pendingSettings = null;

        DB::transaction(function () use ($settings) {
            $this->questions()->delete();

            foreach (array_values((array) ($settings['questions'] ?? [])) as $position => $question) {
                $row = $this->questions()->create([
                    'position' => $position,
                    'key' => $question['key'],
                    'label' => $question['label'],
                    'type' => $question['type'],
                    'required' => (bool) ($question['required'] ?? false),
                    'help' => $question['help'] ?? null,
                ]);

                foreach (array_values((array) ($question['options'] ?? [])) as $index => $value) {
                    $row->options()->create(['position' => $index, 'value' => $value]);
                }
            }

            $this->documentTemplates()->delete();

            foreach (array_values(array_unique(array_map('intval', (array) ($settings['document_template_ids'] ?? [])))) as $position => $id) {
                $this->documentTemplates()->create(['document_template_id' => $id, 'position' => $position]);
            }
        });

        $this->unsetRelation('questions')->unsetRelation('documentTemplates');
    }
}
