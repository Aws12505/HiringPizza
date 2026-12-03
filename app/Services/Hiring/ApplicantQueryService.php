<?php

namespace App\Services\Hiring;

use App\Enums\BookingStatus;
use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantEvent;
use App\Models\HiringWorkflowStage;
use App\Models\InterviewBooking;
use App\Models\JobOpening;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads for the staff applicant pipeline: the list (with per-stage counts) and
 * the single applicant detail.
 */
class ApplicantQueryService
{
    public function resolveStoreByNumber(string $storeNumber): Store
    {
        return Store::query()->where('store_number', $storeNumber)->firstOrFail();
    }

    /**
     * The paginator JSON plus a top-level `stage_counts` ({stage_id: count}) for
     * the same filters without `stage_id`, so the board columns stay truthful
     * while one stage is selected.
     *
     * @param  array<int, int>  $storeIds
     * @return array<string, mixed>
     */
    public function index(?Store $store, array $storeIds, array $filters): array
    {
        $base = $this->filtered($store, $storeIds, $filters);

        $counts = (clone $base)
            ->selectRaw('hiring_workflow_stage_id, COUNT(*) as aggregate')
            ->groupBy('hiring_workflow_stage_id')
            ->pluck('aggregate', 'hiring_workflow_stage_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $direction = ($filters['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $sortColumn = ($filters['sort'] ?? 'newest') === 'stage_entered_at' ? 'stage_entered_at' : 'created_at';

        $page = (clone $base)
            ->when($filters['stage_id'] ?? null, fn (Builder $q, $id) => $q->where('hiring_workflow_stage_id', $id))
            ->with([
                'opening:id,title,store_id',
                'opening.store:id,store_number',
                'stage:id,name,type',
                'owner:id,name',
            ])
            ->withCount(['documents as documents_pending_count' => fn (Builder $q) => $q
                ->where('status', '!=', DocumentStatus::Completed->value)])
            ->orderBy($sortColumn, $direction)
            ->orderBy('id', $direction)
            ->paginate(min((int) ($filters['per_page'] ?? 50), 1000))
            ->withQueryString();

        $nextBookings = $this->nextBookings($page->getCollection()->pluck('id')->all());

        $page->through(fn (Applicant $applicant) => $this->row($applicant, $nextBookings[$applicant->id] ?? null));

        return array_merge($page->toArray(), ['stage_counts' => (object) $counts]);
    }

    /**
     * The full applicant for the detail drawer. Document field values are never
     * included.
     *
     * @return array<string, mixed>
     */
    public function detail(Applicant $applicant): array
    {
        $applicant->load([
            'opening:id,title,slug,status,store_id,location_label,hiring_workflow_id',
            'opening.store:id,store_number',
            'stage',
            'owner:id,name',
        ]);

        $stages = HiringWorkflowStage::query()
            ->where('hiring_workflow_id', $applicant->opening->hiring_workflow_id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $events = $applicant->events()->with('user:id,name')
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        $bookings = $applicant->bookings()->with('slot')->orderByDesc('id')->get();

        $documents = $applicant->documents()
            ->select(['id', 'applicant_id', 'document_template_id', 'name', 'fields', 'status', 'viewed_at', 'completed_at', 'pdf_path', 'sent_by_user_id', 'created_at'])
            ->orderBy('id')->get();

        return array_merge($applicant->attributesToArray(), [
            'answers' => $this->answers($applicant),
            'has_resume' => $applicant->resume_path !== null,
            'days_in_stage' => $this->daysInStage($applicant),
            'opening' => [
                'id' => $applicant->opening->id,
                'title' => $applicant->opening->title,
                'slug' => $applicant->opening->slug,
                'status' => $applicant->opening->status->value,
                'location_label' => $applicant->opening->location_label,
                'store_number' => $applicant->opening->store?->store_number,
            ],
            'stage' => $applicant->stage->toArray(),
            'stages' => $stages->map(fn (HiringWorkflowStage $stage) => [
                'id' => $stage->id,
                'position' => $stage->position,
                'name' => $stage->name,
                'type' => $stage->type->value,
                'settings' => $stage->settings,
            ])->all(),
            'owner' => $applicant->owner?->only(['id', 'name']),
            'events' => $events->map(fn (ApplicantEvent $event) => $this->event($event))->all(),
            'bookings' => $bookings->map->toArray()->all(),
            'documents' => $documents->map(fn ($document) => array_merge(
                collect($document->attributesToArray())->except('pdf_path')->all(),
                ['has_pdf' => $document->pdf_path !== null],
            ))->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function event(ApplicantEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->type,
            'actor' => $event->actor,
            'user_id' => $event->user_id,
            'user_name' => $event->user?->name,
            'data' => $event->data,
            'created_at' => $event->created_at,
        ];
    }

    /**
     * Everything except the stage filter, no ordering: the base of both the
     * page and the stage counts.
     *
     * @param  array<int, int>  $storeIds
     */
    private function filtered(?Store $store, array $storeIds, array $filters): Builder
    {
        $status = $filters['status'] ?? 'active';

        return Applicant::query()
            ->when($store, fn (Builder $q) => $q->whereIn('job_opening_id', $this->openingIds([$store->id])))
            ->when(! $store && $storeIds !== [], fn (Builder $q) => $q->whereIn('job_opening_id', $this->openingIds($storeIds)))
            ->when($filters['job_opening_id'] ?? null, fn (Builder $q, $id) => $q->where('job_opening_id', $id))
            ->when($filters['owner_user_id'] ?? null, fn (Builder $q, $id) => $q->where('owner_user_id', $id))
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                // "ava riv" finds Ava Rivera: every word must hit one of the columns.
                foreach (preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $q->where(fn (Builder $w) => $w
                        ->where('first_name', 'like', "%{$word}%")
                        ->orWhere('last_name', 'like', "%{$word}%")
                        ->orWhere('email', 'like', "%{$word}%")
                        ->orWhere('phone', 'like', "%{$word}%"));
                }
            });
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function openingIds(array $storeIds): Builder
    {
        return JobOpening::query()->select('id')->whereIn('store_id', $storeIds);
    }

    /**
     * @param  array<int, int>  $applicantIds
     * @return array<int, Carbon>
     */
    private function nextBookings(array $applicantIds): array
    {
        if ($applicantIds === []) {
            return [];
        }

        return InterviewBooking::query()
            ->join('interview_slots', 'interview_slots.id', '=', 'interview_bookings.interview_slot_id')
            ->whereIn('interview_bookings.applicant_id', $applicantIds)
            ->where('interview_bookings.status', BookingStatus::Booked->value)
            ->where('interview_slots.starts_at', '>=', now())
            ->groupBy('interview_bookings.applicant_id')
            ->selectRaw('interview_bookings.applicant_id as applicant_id, MIN(interview_slots.starts_at) as next_at')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->applicant_id => Carbon::parse($row->next_at)])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Applicant $applicant, ?Carbon $nextBooking): array
    {
        return array_merge($applicant->attributesToArray(), [
            'answers' => $this->answers($applicant),
            'opening_title' => $applicant->opening?->title,
            'store_number' => $applicant->opening?->store?->store_number,
            'stage_name' => $applicant->stage?->name,
            'stage_type' => $applicant->stage?->type->value,
            'owner_name' => $applicant->owner?->name,
            'days_in_stage' => $this->daysInStage($applicant),
            'next_booking_at' => $nextBooking?->toJSON(),
            'documents_pending_count' => (int) $applicant->documents_pending_count,
        ]);
    }

    /**
     * The answers, with a file answer as its name only: the storage path stays
     * private, the file is downloaded from answers/{key}/file.
     *
     * @return array<string, mixed>|null
     */
    private function answers(Applicant $applicant): ?array
    {
        $answers = $applicant->answers;

        if (! is_array($answers)) {
            return null;
        }

        return array_map(
            fn ($value) => is_array($value) && array_key_exists('path', $value) ? ['name' => $value['name'] ?? null] : $value,
            $answers,
        );
    }

    private function daysInStage(Applicant $applicant): int
    {
        return $applicant->stage_entered_at
            ? max(0, (int) $applicant->stage_entered_at->diffInDays(now()))
            : 0;
    }
}
