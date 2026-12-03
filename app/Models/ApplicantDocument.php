<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ApplicantDocument extends Model
{
    protected $table = 'applicant_documents';

    protected $guarded = [];

    protected $hidden = [
        'values',
        'valueRows',
        'fieldRows',
    ];

    /**
     * `fields` is built from the applicant_document_fields rows; load
     * `fieldRows` where a list is read. `values` is never appended.
     */
    protected $appends = [
        'fields',
    ];

    /**
     * The fields and values set on the model and not saved yet.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $pendingFields = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $pendingValues = null;

    protected static function booted(): void
    {
        static::saved(function (ApplicantDocument $document) {
            $document->writeFields();
            $document->writeValues();
        });
    }

    protected function casts(): array
    {
        return [
            'status' => DocumentStatus::class,
            'viewed_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }

    public function sentByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function fieldRows(): HasMany
    {
        return $this->hasMany(ApplicantDocumentField::class)->orderBy('position')->orderBy('id');
    }

    public function valueRows(): HasMany
    {
        return $this->hasMany(ApplicantDocumentValue::class)->orderBy('id');
    }

    /**
     * The template's fields as they were at send time, each
     * `{key, label, type, required, prefill}`. Setting it replaces all of them
     * when the document is saved.
     *
     * @return Attribute<array<int, array<string, mixed>>, array<int, array<string, mixed>>|null>
     */
    protected function fields(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingFields ?? $this->fieldRows->map(fn (ApplicantDocumentField $field) => [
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
     * What the applicant filled in by field key: text, a bool for a checkbox,
     * `{path, name, mime, size}` for an upload; null until they have. Setting
     * it replaces all of it when the document is saved.
     *
     * @return Attribute<array<string, mixed>|null, array<string, mixed>|null>
     */
    protected function values(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingValues ?? $this->valuesFromRows(),
            set: function (?array $value) {
                $this->pendingValues = $value ?? [];

                return [];
            },
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function valuesFromRows(): ?array
    {
        if ($this->valueRows->isEmpty()) {
            return null;
        }

        $types = collect($this->fields)->pluck('type', 'key');
        $values = [];

        foreach ($this->valueRows as $row) {
            $values[$row->field_key] = match (true) {
                $row->file_path !== null => [
                    'path' => $row->file_path,
                    'name' => $row->file_name,
                    'mime' => $row->file_mime,
                    'size' => $row->file_size,
                ],
                $row->value !== null && $types->get($row->field_key) === 'checkbox' => $row->value === '1',
                default => $row->value,
            };
        }

        return $values;
    }

    /**
     * Replaces the document's field rows with the pending fields.
     */
    private function writeFields(): void
    {
        if ($this->pendingFields === null) {
            return;
        }

        $fields = $this->pendingFields;
        $this->pendingFields = null;

        DB::transaction(function () use ($fields) {
            ApplicantDocumentField::query()->where('applicant_document_id', $this->id)->delete();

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

    /**
     * Replaces the document's value rows (encrypted by their model) with the
     * pending values.
     */
    private function writeValues(): void
    {
        if ($this->pendingValues === null) {
            return;
        }

        $values = $this->pendingValues;
        $this->pendingValues = null;

        DB::transaction(function () use ($values) {
            ApplicantDocumentValue::query()->where('applicant_document_id', $this->id)->delete();

            foreach ($values as $key => $value) {
                $row = ['field_key' => (string) $key];

                if (is_array($value)) {
                    $row += [
                        'file_path' => $value['path'] ?? null,
                        'file_name' => $value['name'] ?? null,
                        'file_mime' => $value['mime'] ?? null,
                        'file_size' => $value['size'] ?? null,
                    ];
                } else {
                    $row['value'] = is_bool($value) ? ($value ? '1' : '0') : ($value === null ? null : (string) $value);
                }

                $this->valueRows()->create($row);
            }
        });

        $this->unsetRelation('valueRows');
    }
}
