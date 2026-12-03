<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Models\JobOpening;
use App\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Interview slots and bookings: the staff calendar, the booking rules shared
 * by staff and the applicant's portal, and the outcome of an interview.
 *
 * Timestamps are stored in UTC. Wall-clock input (a series' start/end time,
 * the from/to dates) is read in `services.hiring.timezone`.
 */
class InterviewService
{
    public const DEFAULT_MIN_NOTICE_HOURS = 2;

    public const PUBLIC_WINDOW_DAYS = 21;

    public function resolveStoreByNumber(string $storeNumber): Store
    {
        return Store::query()->where('store_number', $storeNumber)->firstOrFail();
    }

    public static function timezone(): string
    {
        return (string) config('services.hiring.timezone', 'America/New_York');
    }

    public static function notFound(): never
    {
        throw new HttpResponseException(response()->json(['message' => 'Not found'], 404));
    }

    public static function conflict(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 409));
    }

    // ------------------------------------------------------------------
    // Slots (staff)
    // ------------------------------------------------------------------

    /**
     * @param  array<int, int>  $storeIds  empty = every store
     * @return Collection<int, InterviewSlot>
     */
    public function listSlots(array $storeIds, array $filters): Collection
    {
        $zone = self::timezone();
        $from = isset($filters['from'])
            ? Carbon::createFromFormat('Y-m-d', $filters['from'], $zone)->startOfDay()
            : Carbon::now($zone)->startOfDay();
        $to = isset($filters['to'])
            ? Carbon::createFromFormat('Y-m-d', $filters['to'], $zone)->endOfDay()
            : Carbon::now($zone)->addDays(14)->endOfDay();

        $query = InterviewSlot::query()
            ->with([
                'store:id,store_number',
                'opening:id,title',
                'interviewer:id,name',
                'bookings' => fn ($q) => $q->where('status', '!=', BookingStatus::Cancelled->value)->orderBy('id'),
                'bookings.applicant:id,first_name,last_name,hiring_workflow_stage_id',
                'bookings.applicant.stage:id,name',
            ])
            ->where('starts_at', '>=', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc())
            ->orderBy('starts_at')
            ->orderBy('id');

        if ($storeIds !== []) {
            $query->whereIn('store_id', $storeIds);
        }

        if (! empty($filters['job_opening_id'])) {
            $query->where('job_opening_id', (int) $filters['job_opening_id']);
        }

        return $query->get();
    }

    /**
     * One slot, or a series: `dates[]` + `start_time`/`end_time` split into
     * consecutive `slot_minutes` slots.
     *
     * @return Collection<int, InterviewSlot>
     */
    public function createSlots(Store $store, array $data): Collection
    {
        $this->assertOpeningInStore($store, $data['job_opening_id'] ?? null);

        $common = [
            'store_id' => $store->id,
            'job_opening_id' => $data['job_opening_id'] ?? null,
            'location' => $data['location'] ?? null,
            'capacity' => $data['capacity'] ?? 1,
            'interviewer_user_id' => $data['interviewer_user_id'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        $windows = isset($data['dates'])
            ? $this->seriesWindows($data)
            : [[$this->parseSlotTime($data['starts_at']), $this->parseSlotTime($data['ends_at'])]];

        $now = now();
        foreach ($windows as [$start]) {
            if ($start->lte($now)) {
                throw ValidationException::withMessages([
                    isset($data['dates']) ? 'dates' : 'starts_at' => 'Slots must start in the future.',
                ]);
            }
        }

        $ids = DB::transaction(function () use ($windows, $common) {
            return collect($windows)->map(fn (array $window) => InterviewSlot::query()->create($common + [
                'starts_at' => $window[0],
                'ends_at' => $window[1],
            ])->id)->all();
        });

        return $this->loadForPayload(InterviewSlot::query()->whereIn('id', $ids)->orderBy('starts_at')->orderBy('id'));
    }

    public function updateSlot(Store $store, InterviewSlot $slot, array $data): InterviewSlot
    {
        /** @var array<int, Applicant> $moved applicants to tell about the new time */
        $moved = [];

        $slot = DB::transaction(function () use ($store, $slot, $data, &$moved) {
            $slot = InterviewSlot::query()->lockForUpdate()->findOrFail($slot->id);

            if (array_key_exists('job_opening_id', $data)) {
                $this->assertOpeningInStore($store, $data['job_opening_id']);

                if ($data['job_opening_id'] !== null) {
                    $foreign = $slot->bookings()
                        ->where('status', '!=', BookingStatus::Cancelled->value)
                        ->whereHas('applicant', fn ($q) => $q->where('job_opening_id', '!=', $data['job_opening_id']))
                        ->exists();

                    if ($foreign) {
                        throw ValidationException::withMessages([
                            'job_opening_id' => 'Applicants of other openings are booked into this slot.',
                        ]);
                    }
                }
            }

            $starts = isset($data['starts_at']) ? $this->parseSlotTime($data['starts_at']) : $slot->starts_at;
            $ends = isset($data['ends_at']) ? $this->parseSlotTime($data['ends_at']) : $slot->ends_at;

            if ($ends->lte($starts)) {
                throw ValidationException::withMessages(['ends_at' => 'The end must be after the start.']);
            }

            if (isset($data['capacity']) && $data['capacity'] < $this->activeBookings($slot)) {
                throw ValidationException::withMessages([
                    'capacity' => 'The capacity cannot be lower than the number of bookings ('.$this->activeBookings($slot).').',
                ]);
            }

            $startChanged = ! $starts->equalTo($slot->starts_at);

            if ($startChanged && $starts->lte(now())) {
                throw ValidationException::withMessages(['starts_at' => 'Slots must start in the future.']);
            }

            $slot->fill(array_intersect_key($data, array_flip([
                'location', 'capacity', 'job_opening_id', 'interviewer_user_id', 'notes',
            ])));
            $slot->starts_at = $starts;
            $slot->ends_at = $ends;
            $slot->save();

            if ($startChanged) {
                $booked = $slot->bookings()->where('status', BookingStatus::Booked->value)->with('applicant')->get();

                // The reminder was for the old time: it is due again for the new one.
                $slot->bookings()->whereKey($booked->modelKeys())->update(['reminder_sent_at' => null]);

                $moved = $booked->map->applicant
                    ->filter(fn (?Applicant $applicant) => $applicant?->status === ApplicantStatus::Active)
                    ->values()
                    ->all();
            }

            return $slot;
        });

        foreach ($moved as $applicant) {
            $this->tellTimeChanged($applicant, $slot);
        }

        return $slot;
    }

    public function deleteSlot(InterviewSlot $slot): void
    {
        DB::transaction(function () use ($slot) {
            $slot = InterviewSlot::query()->lockForUpdate()->findOrFail($slot->id);

            if ($this->activeBookings($slot) > 0) {
                self::conflict('This slot has bookings. Cancel them first.');
            }

            $slot->delete();
        });
    }

    public function loadSlot(InterviewSlot $slot): InterviewSlot
    {
        return $this->loadForPayload(InterviewSlot::query()->whereKey($slot->id))->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function slotPayload(InterviewSlot $slot): array
    {
        $bookings = $slot->bookings->where('status', '!=', BookingStatus::Cancelled);

        return [
            'id' => $slot->id,
            'store_number' => $slot->store?->store_number,
            'starts_at' => $slot->starts_at->toIso8601ZuluString(),
            'ends_at' => $slot->ends_at->toIso8601ZuluString(),
            'location' => $slot->location,
            'capacity' => $slot->capacity,
            'booked_count' => $bookings->count(),
            'notes' => $slot->notes,
            'job_opening' => $slot->opening ? ['id' => $slot->opening->id, 'title' => $slot->opening->title] : null,
            'interviewer' => $slot->interviewer ? ['id' => $slot->interviewer->id, 'name' => $slot->interviewer->name] : null,
            'bookings' => $bookings->values()->map(fn (InterviewBooking $booking) => [
                'id' => $booking->id,
                'status' => $booking->status->value,
                'outcome_note' => $booking->outcome_note,
                'applicant' => [
                    'id' => $booking->applicant->id,
                    'first_name' => $booking->applicant->first_name,
                    'last_name' => $booking->applicant->last_name,
                    'stage_name' => $booking->applicant->stage?->name,
                ],
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function bookingPayload(InterviewBooking $booking): array
    {
        $booking->loadMissing('slot');

        return [
            'id' => $booking->id,
            'status' => $booking->status->value,
            'outcome_note' => $booking->outcome_note,
            'applicant_id' => $booking->applicant_id,
            'interview_slot_id' => $booking->interview_slot_id,
            'starts_at' => $booking->slot->starts_at->toIso8601ZuluString(),
            'ends_at' => $booking->slot->ends_at->toIso8601ZuluString(),
            'location' => $booking->slot->location,
        ];
    }

    // ------------------------------------------------------------------
    // Booking rules
    // ------------------------------------------------------------------

    /**
     * Books the applicant into the slot. Moving to another slot cancels the
     * earlier future booking (a reschedule). Staff may book in any stage; the
     * portal passes `$interviewStageOnly` and is held to an interview stage.
     */
    public function book(Applicant $applicant, InterviewSlot $slot, string $actor, ?int $userId = null, bool $interviewStageOnly = false): InterviewBooking
    {
        $booking = DB::transaction(function () use ($applicant, $slot, $actor, $userId, $interviewStageOnly) {
            // Lock the slot so two bookings cannot both take the last place.
            $slot = InterviewSlot::query()->lockForUpdate()->findOrFail($slot->id);
            $applicant = Applicant::query()->lockForUpdate()->with('opening')->findOrFail($applicant->id);

            if ($applicant->status !== ApplicantStatus::Active) {
                self::conflict('This application is no longer active.');
            }

            // The caller checked the stage before the lock: it may have moved since.
            if ($interviewStageOnly) {
                $this->assertCanSchedule($applicant);
            }

            if ((int) $slot->store_id !== (int) $applicant->opening->store_id
                || ($slot->job_opening_id !== null && (int) $slot->job_opening_id !== (int) $applicant->job_opening_id)) {
                throw ValidationException::withMessages([
                    'interview_slot_id' => 'This slot is not available for this applicant.',
                ]);
            }

            if ($slot->starts_at->lt(now()->addHours($this->minNoticeHours($applicant)))) {
                throw ValidationException::withMessages([
                    'interview_slot_id' => 'This slot starts too soon to be booked.',
                ]);
            }

            $current = $applicant->bookings()
                ->where('status', BookingStatus::Booked->value)
                ->whereHas('slot', fn ($q) => $q->where('starts_at', '>', now()))
                ->with('slot')
                ->get();

            if ($current->contains('interview_slot_id', $slot->id)) {
                throw ValidationException::withMessages([
                    'interview_slot_id' => 'The applicant is already booked into this slot.',
                ]);
            }

            if ($this->activeBookings($slot) >= $slot->capacity) {
                throw ValidationException::withMessages(['interview_slot_id' => 'This slot is full.']);
            }

            foreach ($current as $previous) {
                $previous->update(['status' => BookingStatus::Cancelled]);
                ApplicantTimeline::record($applicant, 'interview_cancelled', [
                    'booking_id' => $previous->id,
                    'slot_id' => $previous->interview_slot_id,
                    'starts_at' => $previous->slot->starts_at->toIso8601ZuluString(),
                    'reason' => 'rescheduled',
                ], $actor, $userId);
            }

            $booking = InterviewBooking::query()->create([
                'interview_slot_id' => $slot->id,
                'applicant_id' => $applicant->id,
                'status' => BookingStatus::Booked,
            ]);

            ApplicantTimeline::record($applicant, 'interview_booked', [
                'booking_id' => $booking->id,
                'slot_id' => $slot->id,
                'starts_at' => $slot->starts_at->toIso8601ZuluString(),
                'location' => $slot->location,
            ], $actor, $userId);

            return $booking->setRelation('slot', $slot)->setRelation('applicant', $applicant);
        });

        app(AutomationEngine::class)->fire($booking->applicant, 'interview_booked');

        return $booking;
    }

    /**
     * Cancels the applicant's future booked interviews (the applicant was
     * rejected, hired or withdrew), which frees the places. Past ones stay.
     */
    public function cancelFutureBookings(Applicant $applicant, string $reason, string $actor = 'system', ?int $userId = null): void
    {
        $bookings = $applicant->bookings()
            ->where('status', BookingStatus::Booked->value)
            ->whereHas('slot', fn ($q) => $q->where('starts_at', '>', now()))
            ->with('slot')
            ->orderBy('id')
            ->get();

        foreach ($bookings as $booking) {
            $booking->update(['status' => BookingStatus::Cancelled]);

            ApplicantTimeline::record($applicant, 'interview_cancelled', [
                'booking_id' => $booking->id,
                'slot_id' => $booking->interview_slot_id,
                'starts_at' => $booking->slot->starts_at->toIso8601ZuluString(),
                'reason' => $reason,
            ], $actor, $userId);
        }
    }

    /**
     * Staff marks how the interview went: attended, no_show or cancelled.
     */
    public function recordOutcome(InterviewBooking $booking, BookingStatus $status, ?string $note, ?int $userId): InterviewBooking
    {
        $changed = false;

        $booking = DB::transaction(function () use ($booking, $status, $note, $userId, &$changed) {
            $booking = InterviewBooking::query()->lockForUpdate()->with(['slot', 'applicant'])->findOrFail($booking->id);

            if ($booking->status === BookingStatus::Cancelled) {
                self::conflict('This booking was cancelled.');
            }

            if ($booking->status === $status && ($note === null || $note === $booking->outcome_note)) {
                return $booking;
            }

            $changed = $booking->status !== $status;

            $booking->update([
                'status' => $status,
                'outcome_note' => $note ?? $booking->outcome_note,
            ]);

            ApplicantTimeline::record($booking->applicant, 'interview_outcome', [
                'booking_id' => $booking->id,
                'status' => $status->value,
                'note' => $note,
                'starts_at' => $booking->slot->starts_at->toIso8601ZuluString(),
            ], 'user', $userId);

            return $booking;
        });

        if ($changed) {
            $trigger = match ($status) {
                BookingStatus::Attended => 'interview_attended',
                BookingStatus::NoShow => 'interview_no_show',
                default => null,
            };

            if ($trigger !== null) {
                app(AutomationEngine::class)->fire($booking->applicant, $trigger);
            }
        }

        return $booking;
    }

    /**
     * The applicant cancels their own future booking from the portal.
     */
    public function cancelByApplicant(Applicant $applicant, InterviewBooking $booking): InterviewBooking
    {
        return DB::transaction(function () use ($applicant, $booking) {
            $booking = InterviewBooking::query()->lockForUpdate()->with('slot')->findOrFail($booking->id);

            if ($booking->applicant_id !== $applicant->id) {
                self::notFound();
            }

            if ($booking->status !== BookingStatus::Booked) {
                self::conflict('This booking can no longer be cancelled.');
            }

            if ($booking->slot->starts_at->lte(now())) {
                self::conflict('This interview has already started.');
            }

            $booking->update(['status' => BookingStatus::Cancelled]);

            ApplicantTimeline::record($applicant, 'interview_cancelled', [
                'booking_id' => $booking->id,
                'slot_id' => $booking->interview_slot_id,
                'starts_at' => $booking->slot->starts_at->toIso8601ZuluString(),
                'reason' => 'cancelled_by_applicant',
            ], 'applicant');

            return $booking;
        });
    }

    // ------------------------------------------------------------------
    // The applicant's portal
    // ------------------------------------------------------------------

    /**
     * The applicant must be active and sitting in an interview stage.
     */
    public function assertCanSchedule(Applicant $applicant): void
    {
        $applicant->loadMissing('stage');

        if ($applicant->status !== ApplicantStatus::Active || $applicant->stage?->type !== StageType::Interview) {
            self::conflict('Interviews cannot be scheduled right now.');
        }
    }

    /**
     * Open slots for the applicant: far enough ahead, within three weeks, not
     * full, in their store and for their opening (or any opening).
     *
     * @return Collection<int, InterviewSlot>
     */
    public function availableSlots(Applicant $applicant): Collection
    {
        $applicant->loadMissing('opening');
        $from = now()->addHours($this->minNoticeHours($applicant));

        return InterviewSlot::query()
            ->withCount(['bookings as active_bookings_count' => fn (Builder $q) => $q->where('status', '!=', BookingStatus::Cancelled->value)])
            ->where('store_id', $applicant->opening->store_id)
            ->where(fn (Builder $q) => $q->whereNull('job_opening_id')->orWhere('job_opening_id', $applicant->job_opening_id))
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<=', now()->addDays(self::PUBLIC_WINDOW_DAYS))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (InterviewSlot $slot) => $slot->active_bookings_count < $slot->capacity)
            ->values();
    }

    /**
     * Hours of notice the interview stage asks for. Read from the applicant's
     * stage when it is the interview stage, else from the workflow's.
     */
    public function minNoticeHours(Applicant $applicant): int
    {
        $applicant->loadMissing('stage', 'opening');

        $stage = $applicant->stage?->type === StageType::Interview
            ? $applicant->stage
            : $applicant->opening->workflow()->first()?->stages()->where('type', StageType::Interview->value)->first();

        return max(0, (int) ($stage?->settings['min_notice_hours'] ?? self::DEFAULT_MIN_NOTICE_HOURS));
    }

    // ------------------------------------------------------------------

    /**
     * A slot time as UTC. A value with an explicit offset (or Z) keeps it; one
     * without is wall-clock time in the hiring time zone, like a series.
     */
    private function parseSlotTime(string $value): Carbon
    {
        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', trim($value))) {
            return Carbon::parse($value)->utc();
        }

        return Carbon::parse($value, self::timezone())->utc();
    }

    /**
     * Emails an applicant the new time of their interview. A failed email never
     * undoes the change.
     */
    private function tellTimeChanged(Applicant $applicant, InterviewSlot $slot): void
    {
        try {
            $applicant->loadMissing('opening.store');
            $starts = $slot->starts_at->copy()->timezone(self::timezone());

            $html = '<p>Hi {{first_name}},</p>'
                .'<p>Your interview'
                .($applicant->opening ? ' for <strong>'.e($applicant->opening->title).'</strong>' : '')
                .' moved to <strong>'.e($starts->format('l, F j, Y \a\t g:i A T')).'</strong>.</p>';

            if ($slot->location) {
                $html .= '<p>Location: '.e($slot->location).'</p>';
            }

            $html .= '<p>Can\'t make the new time? <a href="{{portal_link}}">Pick another time</a>.</p>';

            app(ApplicantMailer::class)->sendRaw($applicant, 'Your interview time changed', $html);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function activeBookings(InterviewSlot $slot): int
    {
        return $slot->bookings()->where('status', '!=', BookingStatus::Cancelled->value)->count();
    }

    private function assertOpeningInStore(Store $store, mixed $openingId): void
    {
        if ($openingId === null) {
            return;
        }

        if (! JobOpening::query()->where('store_id', $store->id)->whereKey($openingId)->exists()) {
            throw ValidationException::withMessages(['job_opening_id' => 'The opening does not belong to this store.']);
        }
    }

    /**
     * @return array<int, array{0: CarbonInterface, 1: CarbonInterface}>
     */
    private function seriesWindows(array $data): array
    {
        $zone = self::timezone();
        $length = (int) $data['slot_minutes'];
        $windows = [];

        foreach (array_unique($data['dates']) as $date) {
            $start = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$data['start_time'], $zone)->utc();
            $end = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$data['end_time'], $zone)->utc();

            for ($cursor = $start->copy(); $cursor->copy()->addMinutes($length)->lte($end); $cursor->addMinutes($length)) {
                $windows[] = [$cursor->copy(), $cursor->copy()->addMinutes($length)];
            }
        }

        if ($windows === []) {
            throw ValidationException::withMessages(['slot_minutes' => 'The time window is shorter than one slot.']);
        }

        usort($windows, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $windows;
    }

    /**
     * @return Collection<int, InterviewSlot>
     */
    private function loadForPayload(Builder $query): Collection
    {
        return $query->with([
            'store:id,store_number',
            'opening:id,title',
            'interviewer:id,name',
            'bookings' => fn ($q) => $q->where('status', '!=', BookingStatus::Cancelled->value)->orderBy('id'),
            'bookings.applicant:id,first_name,last_name,hiring_workflow_stage_id',
            'bookings.applicant.stage:id,name',
        ])->get();
    }
}
