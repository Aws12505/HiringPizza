<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class DocumentTemplate extends Model
{
    protected $table = 'document_templates';

    protected $guarded = [];

    protected $hidden = [
        'fieldRows',
    ];

    /**
     * `fields` is built from the document_template_fields rows; load
     * `fieldRows` where a list is read.
     */
    protected $appends = [
        'fields',
    ];

    /**
     * The fields set on the model and not saved yet.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $pendingFields = null;

    protected static function booted(): void
    {
        static::saved(fn (DocumentTemplate $template) => $template->writeFields());
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class);
    }

    public function fieldRows(): HasMany
    {
        return $this->hasMany(DocumentTemplateField::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The fill fields, in order, each `{key, label, type, required, prefill}`.
     * Setting it replaces all of them when the template is saved.
     *
     * @return Attribute<array<int, array<string, mixed>>, array<int, array<string, mixed>>|null>
     */
    protected function fields(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingFields ?? $this->fieldRows->map(fn (DocumentTemplateField $field) => [
                'key' => $field->key,
                'label' => $field->label,
                'type' => $field->type,
                'required' => $field->required,
                'prefill' => $field->prefill,
            ])->all(),
            set: function (?array $value) {
                $this->pendingFields = array_values($value ?? []);

                return [];
            },
        );
    }

    /**
     * Replaces the template's field rows with the pending fields.
     */
    private function writeFields(): void
    {
        if ($this->pendingFields === null) {
            return;
        }

        $fields = $this->pendingFields;
        $this->pendingFields = null;

        DB::transaction(function () use ($fields) {
            DocumentTemplateField::query()->where('document_template_id', $this->id)->delete();

            foreach ($fields as $position => $field) {
                $this->fieldRows()->create([
                    'position' => $position,
                    'key' => $field['key'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'required' => (bool) ($field['required'] ?? false),
                    'prefill' => $field['prefill'] ?? null,
                ]);
            }
        });

        $this->unsetRelation('fieldRows');
    }
}
