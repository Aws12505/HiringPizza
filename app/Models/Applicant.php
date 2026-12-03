<?php

namespace App\Models;

use App\Enums\ApplicantStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Applicant extends Model
{
    protected $table = 'applicants';

    protected $guarded = [];

    protected $hidden = [
        'portal_token',
        'portal_token_hash',
        'resume_path',
        'answerRows',
    ];

    /**
     * `answers` is built from the applicant_answers rows; load `answerRows`
     * where a list is read.
     */
    protected $appends = [
        'answers',
    ];

    /**
     * The answers set on the model and not saved yet.
     *
     * @var array<string, mixed>|null
     */
    private ?array $pendingAnswers = null;

    protected static function booted(): void
    {
        static::saved(fn (Applicant $applicant) => $applicant->writeAnswers());
    }

    protected function casts(): array
    {
        return [
            'status' => ApplicantStatus::class,
            'portal_token' => 'encrypted',
            'stage_entered_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'hired_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'rejected_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function opening(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class, 'job_opening_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflowStage::class, 'hiring_workflow_stage_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function answerRows(): HasMany
    {
        return $this->hasMany(ApplicantAnswer::class)->orderBy('id');
    }

    /**
     * The answers by question key: a string (or int, float, bool as given), a
     * list for a multiselect, `{path, name}` for a file. Setting it replaces
     * all of them when the applicant is saved.
     *
     * @return Attribute<array<string, mixed>, array<string, mixed>|null>
     */
    protected function answers(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingAnswers ?? $this->answersFromRows(),
            set: function (?array $value) {
                $this->pendingAnswers = $value ?? [];

                return [];
            },
        );
    }

    public function events(): HasMany
    {
        return $this->hasMany(ApplicantEvent::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(InterviewBooking::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class);
    }

    public function automationRuns(): HasMany
    {
        return $this->hasMany(HiringAutomationRun::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /**
     * @return array<string, mixed>
     */
    private function answersFromRows(): array
    {
        $answers = [];

        foreach ($this->answerRows as $row) {
            $key = $row->question_key;

            if ($row->file_path !== null) {
                $answers[$key] = ['path' => $row->file_path, 'name' => $row->file_name];
            } elseif ($row->is_list) {
                $answers[$key] ??= [];

                if ($row->value !== null) {
                    $answers[$key][] = $this->typed($row->value, $row->value_type);
                }
            } else {
                $answers[$key] = $row->value === null ? null : $this->typed($row->value, $row->value_type);
            }
        }

        return $answers;
    }

    private function typed(string $value, string $type): string|int|float|bool
    {
        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => $value === '1',
            default => $value,
        };
    }

    /**
     * Replaces the applicant's answer rows with the pending answers.
     */
    private function writeAnswers(): void
    {
        if ($this->pendingAnswers === null) {
            return;
        }

        $answers = $this->pendingAnswers;
        $this->pendingAnswers = null;

        DB::transaction(function () use ($answers) {
            ApplicantAnswer::query()->where('applicant_id', $this->id)->delete();

            foreach ($answers as $key => $answer) {
                if (is_array($answer) && ! array_is_list($answer) && array_key_exists('path', $answer)) {
                    $this->answerRows()->create([
                        'question_key' => (string) $key,
                        'file_path' => $answer['path'],
                        'file_name' => $answer['name'] ?? null,
                    ]);
                } elseif (is_array($answer)) {
                    // A list: one row per choice, an empty one keeps the key.
                    foreach ($answer === [] ? [null] : array_values($answer) as $position => $choice) {
                        $this->answerRows()->create([
                            'question_key' => (string) $key,
                            'position' => $position,
                            'is_list' => true,
                        ] + $this->valueColumns($choice));
                    }
                } else {
                    $this->answerRows()->create(['question_key' => (string) $key] + $this->valueColumns($answer));
                }
            }
        });

        $this->unsetRelation('answerRows');
    }

    /**
     * @return array{value: string|null, value_type: string}
     */
    private function valueColumns(mixed $value): array
    {
        return match (true) {
            is_bool($value) => ['value' => $value ? '1' : '0', 'value_type' => 'bool'],
            is_int($value) => ['value' => (string) $value, 'value_type' => 'int'],
            is_float($value) => ['value' => (string) $value, 'value_type' => 'float'],
            default => ['value' => $value === null ? null : (string) $value, 'value_type' => 'string'],
        };
    }
}
