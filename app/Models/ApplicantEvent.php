<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One line of an applicant's timeline. What the event is about is `data`, built
 * from plain columns (and `items` for lists): SHAPES says, per event type, which
 * keys it carries and the column each one lives in.
 */
class ApplicantEvent extends Model
{
    /**
     * Per event type: the keys of `data`, in order, each as `key` (a column of
     * the same name), `key => column`, or `key => null` for a list kept in
     * applicant_event_items.
     */
    public const SHAPES = [
        'applied' => ['source'],
        'stage_changed' => ['from_stage_id', 'from_stage', 'to_stage_id', 'to_stage', 'reason'],
        'rejected' => ['reason'],
        'withdrawn' => [],
        'note' => ['body'],
        'owner_changed' => ['from_user_id', 'from_name', 'to_user_id', 'to_name'],
        'email_sent' => ['subject', 'message_template_id'],
        'automation_ran' => ['automation_id', 'name' => 'automation_name', 'trigger', 'actions' => null, 'result', 'error'],
        'interview_booked' => ['booking_id', 'slot_id', 'starts_at', 'location'],
        'interview_cancelled' => ['booking_id', 'slot_id', 'starts_at', 'reason'],
        'interview_outcome' => ['booking_id', 'status' => 'outcome', 'note', 'starts_at'],
        'documents_sent' => ['documents' => null],
        'document_viewed' => ['document_id', 'name' => 'document_name'],
        'document_completed' => ['document_id', 'name' => 'document_name'],
        'hired' => ['employee_id'],
        'answers_submitted' => ['stage_id'],
    ];

    /**
     * The types whose keys are there even when null; for the others a null
     * key is simply left out.
     */
    private const KEEPS_NULLS = ['owner_changed', 'email_sent', 'interview_booked', 'interview_outcome'];

    /**
     * Every column that holds a piece of `data`.
     */
    private const COLUMNS = [
        'source', 'stage_id', 'from_stage_id', 'from_stage', 'to_stage_id', 'to_stage', 'reason', 'body',
        'from_user_id', 'from_name', 'to_user_id', 'to_name', 'subject', 'message_template_id',
        'automation_id', 'automation_name', 'trigger', 'result', 'error', 'booking_id', 'slot_id',
        'starts_at', 'location', 'outcome', 'note', 'document_id', 'document_name', 'employee_id',
    ];

    protected $table = 'applicant_events';

    protected $guarded = [];

    protected $hidden = [
        ...self::COLUMNS,
        'items',
    ];

    /**
     * `data` is built from the columns; load `items` where a list is read.
     */
    protected $appends = [
        'data',
    ];

    /**
     * The data set on the model and not saved yet.
     *
     * @var array<string, mixed>|null
     */
    private ?array $pendingData = null;

    /**
     * The list entries of the pending data, written once the event has an id.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $pendingItems = [];

    protected static function booted(): void
    {
        static::saving(fn (ApplicantEvent $event) => $event->fillColumns());
        static::saved(fn (ApplicantEvent $event) => $event->writeItems());
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ApplicantEventItem::class)->orderBy('id');
    }

    /**
     * What the event is about, only the keys its type carries; null when it
     * carries none. Setting it replaces all of it when the event is saved.
     *
     * @return Attribute<array<string, mixed>|null, array<string, mixed>|null>
     */
    protected function data(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->pendingData ?? $this->dataFromColumns(),
            set: function (?array $value) {
                $this->pendingData = $value ?? [];

                return [];
            },
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dataFromColumns(): ?array
    {
        $keepsNulls = in_array($this->type, self::KEEPS_NULLS, true);
        $data = [];

        foreach (self::SHAPES[$this->type] ?? [] as $key => $column) {
            if (is_int($key)) {
                $key = $column;
            }

            $value = match (true) {
                $column === null => $this->listOf($key),
                $column === 'starts_at' => $this->starts_at?->toIso8601ZuluString(),
                default => $this->{$column},
            };

            if ($value !== null || $keepsNulls) {
                $data[$key] = $value;
            }
        }

        return $data === [] ? null : $data;
    }

    /**
     * @return array<int, mixed>
     */
    private function listOf(string $key): array
    {
        if ($key === 'documents') {
            return $this->items->pluck('label')->all();
        }

        return $this->items->map(fn (ApplicantEventItem $item) => array_filter([
            'type' => $item->kind,
            'result' => $item->result,
            'error' => $item->error,
        ], fn ($value) => $value !== null))->all();
    }

    /**
     * Before the save: the pending data goes into the columns.
     */
    private function fillColumns(): void
    {
        if ($this->pendingData === null) {
            return;
        }

        // A timeline entry never blocks the action it records: an unknown type or key is reported and dropped.
        $shape = self::SHAPES[$this->type] ?? [];

        if (! array_key_exists($this->type, self::SHAPES)) {
            report(new InvalidArgumentException("Unknown applicant event type [{$this->type}]."));
        }

        foreach (self::COLUMNS as $column) {
            $this->setAttribute($column, null);
        }

        $this->pendingItems = [];

        foreach ($this->pendingData as $key => $value) {
            if (! array_key_exists($key, $shape) && ! in_array($key, $shape, true)) {
                report(new InvalidArgumentException("The applicant event type [{$this->type}] has no [{$key}] data."));

                continue;
            }

            $column = $shape[$key] ?? $key;

            if (array_key_exists($key, $shape) && $shape[$key] === null) {
                foreach (array_values((array) $value) as $item) {
                    $this->pendingItems[] = $key === 'documents'
                        ? ['kind' => 'document', 'label' => $item]
                        : ['kind' => $item['type'] ?? '', 'result' => $item['result'] ?? null, 'error' => $item['error'] ?? null];
                }

                continue;
            }

            $this->setAttribute($column, $value);
        }
    }

    /**
     * After the save: the list entries replace the old ones.
     */
    private function writeItems(): void
    {
        if ($this->pendingData === null) {
            return;
        }

        $items = $this->pendingItems;
        $this->pendingData = null;
        $this->pendingItems = [];

        DB::transaction(function () use ($items) {
            ApplicantEventItem::query()->where('applicant_event_id', $this->id)->delete();

            foreach ($items as $position => $item) {
                $this->items()->create($item + ['position' => $position]);
            }
        });

        $this->unsetRelation('items');
    }
}
