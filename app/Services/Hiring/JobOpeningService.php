<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\OpeningStatus;
use App\Models\Applicant;
use App\Models\JobOpening;
use App\Models\Store;
use App\Support\RichText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobOpeningService
{
    private const FIELDS = [
        'title', 'position_id', 'hiring_workflow_id', 'description', 'location_label',
        'pay_min', 'pay_max', 'pay_period', 'employment_type', 'shift_type', 'availability_type',
        'opens_at', 'closes_at',
    ];

    public function resolveStoreByNumber(string $storeNumber): Store
    {
        return Store::query()->where('store_number', $storeNumber)->firstOrFail();
    }

    /**
     * One store when $store is given, otherwise the listed store ids (empty = every store).
     *
     * @param  array<int, int>  $storeIds
     */
    public function index(?Store $store, array $storeIds, array $filters): LengthAwarePaginator
    {
        $query = JobOpening::query()
            ->with(['store:id,store_number', 'position:id,label', 'workflow:id,name'])
            ->withCount([
                'applicants as total_count',
                'applicants as active_count' => fn (Builder $q) => $q->where('status', ApplicantStatus::Active->value),
            ])
            ->when($store, fn (Builder $q) => $q->where('store_id', $store->id))
            ->when(! $store && $storeIds !== [], fn (Builder $q) => $q->whereIn('store_id', $storeIds))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                $q->where(fn (Builder $w) => $w
                    ->where('title', 'like', "%{$term}%")
                    ->orWhere('location_label', 'like', "%{$term}%"));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $perPage = min((int) ($filters['per_page'] ?? 50), 1000);

        return $query->paginate($perPage)->withQueryString()
            ->through(fn (JobOpening $opening) => $this->present($opening));
    }

    /**
     * The opening with its workflow's stages and how many applicants sit in each.
     */
    public function show(JobOpening $opening): array
    {
        $opening = $this->loaded($opening);
        $opening->load('workflow.stages');

        $perStage = Applicant::query()
            ->where('job_opening_id', $opening->id)
            ->selectRaw('hiring_workflow_stage_id, COUNT(*) as aggregate')
            ->groupBy('hiring_workflow_stage_id')
            ->pluck('aggregate', 'hiring_workflow_stage_id');

        $workflow = $opening->workflow;

        return array_merge($this->present($opening), [
            'workflow' => [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'is_active' => $workflow->is_active,
                'stages' => $workflow->stages->map(fn ($stage) => [
                    'id' => $stage->id,
                    'position' => $stage->position,
                    'name' => $stage->name,
                    'type' => $stage->type->value,
                    'settings' => $stage->settings,
                    'applicants_count' => (int) ($perStage[$stage->id] ?? 0),
                ])->all(),
            ],
        ]);
    }

    public function create(Store $store, array $data): array
    {
        $opening = DB::transaction(function () use ($store, $data) {
            return JobOpening::query()->create(array_merge($this->attributes($data), [
                'store_id' => $store->id,
                'slug' => $this->makeSlug($data['title'], $store),
                'status' => OpeningStatus::Draft,
                'created_by_user_id' => Auth::id(),
            ]));
        });

        return $this->present($this->loaded($opening));
    }

    public function update(JobOpening $opening, array $data): array
    {
        DB::transaction(function () use ($opening, $data) {
            $changesWorkflow = (int) $data['hiring_workflow_id'] !== (int) $opening->hiring_workflow_id;

            if ($changesWorkflow && $opening->applicants()->exists()) {
                throw ValidationException::withMessages([
                    'hiring_workflow_id' => 'The workflow cannot change once the opening has applicants.',
                ]);
            }

            $opening->update($this->attributes($data));
        });

        return $this->present($this->loaded($opening));
    }

    public function setStatus(JobOpening $opening, OpeningStatus $status): array
    {
        DB::transaction(function () use ($opening, $status) {
            $attributes = ['status' => $status];

            if ($status === OpeningStatus::Open && $opening->opens_at === null) {
                $attributes['opens_at'] = now();
            }

            $opening->update($attributes);
        });

        return $this->present($this->loaded($opening));
    }

    /**
     * The row shape shared by every opening response.
     */
    public function present(JobOpening $opening): array
    {
        return array_merge($opening->attributesToArray(), [
            'store_number' => $opening->store?->store_number,
            'position_label' => $opening->position?->label,
            'workflow_name' => $opening->workflow?->name,
            'active_count' => (int) $opening->active_count,
            'total_count' => (int) $opening->total_count,
            'apply_url' => PortalToken::applyUrl($opening->slug),
        ]);
    }

    private function loaded(JobOpening $opening): JobOpening
    {
        return $opening->load(['store:id,store_number', 'position:id,label', 'workflow:id,name'])
            ->loadCount([
                'applicants as total_count',
                'applicants as active_count' => fn (Builder $q) => $q->where('status', ApplicantStatus::Active->value),
            ]);
    }

    private function attributes(array $data): array
    {
        $attributes = [];

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }

        if (isset($attributes['description'])) {
            $attributes['description'] = RichText::clean($attributes['description']);
        }

        return $attributes;
    }

    private function makeSlug(string $title, Store $store): string
    {
        $base = (Str::slug($title) ?: 'opening').'-'.Str::lower($store->store_number);

        do {
            $slug = $base.'-'.Str::lower(Str::random(4));
        } while (JobOpening::query()->where('slug', $slug)->exists());

        return $slug;
    }
}
