<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\BookingStatus;
use App\Enums\DocumentStatus;
use App\Enums\OpeningStatus;
use App\Enums\QuestionType;
use App\Enums\StageType;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\HiringWorkflowStage;
use App\Models\JobOpening;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Everything the public apply page and the applicant portal do: show an
 * opening, take an application, show the applicant their own status, take
 * later answers and let them withdraw. The applicant's secret portal token is
 * the only credential.
 */
class PublicApplyService
{
    private const DISK = 'local';

    private const FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'];

    private const FILE_MAX_KB = 10240;

    /**
     * Seconds a visitor must spend on the apply page before the form is accepted.
     */
    public const MIN_FILL_SECONDS = 3;

    // ---------------------------------------------------------------- openings

    /**
     * An opening taking applications: 404 when unknown or draft, 410 when paused,
     * closed or outside its opens_at/closes_at window.
     */
    public function findOpen(string $slug): JobOpening
    {
        $opening = JobOpening::query()->with(['store', 'position'])->where('slug', $slug)->first();

        if ($opening === null || $opening->status === OpeningStatus::Draft) {
            throw new HttpResponseException(response()->json(['message' => 'Not found'], 404));
        }

        $now = now();
        $open = $opening->status === OpeningStatus::Open
            && ($opening->opens_at === null || $opening->opens_at->lte($now))
            && ($opening->closes_at === null || $opening->closes_at->gt($now));

        if (! $open) {
            throw new HttpResponseException(response()->json(
                ['message' => 'This job is no longer taking applications.'],
                410,
            ));
        }

        return $opening;
    }

    /**
     * @return array<string, mixed>
     */
    public function openingPayload(JobOpening $opening): array
    {
        return [
            'slug' => $opening->slug,
            'title' => $opening->title,
            'store_number' => $opening->store->store_number,
            'location_label' => $opening->location_label,
            'description' => $opening->description,
            'pay_min' => $opening->pay_min === null ? null : (float) $opening->pay_min,
            'pay_max' => $opening->pay_max === null ? null : (float) $opening->pay_max,
            'pay_period' => $opening->pay_period,
            'employment_type' => $opening->employment_type,
            'shift_type' => $opening->shift_type?->value,
            'availability_type' => $opening->availability_type?->value,
            'position' => $opening->position?->label,
            'questions' => $this->questionsOf($opening->workflow()->firstOrFail()->firstStage()),
            'form_token' => $this->formToken($opening),
        ];
    }

    /**
     * Server-issued proof of when the apply page was opened: the slug and the
     * issue time, encrypted. The apply request must send it back.
     */
    public function formToken(JobOpening $opening): string
    {
        return Crypt::encryptString(json_encode([
            'slug' => $opening->slug,
            'issued_at' => (float) now()->format('U.u'),
        ]));
    }

    /**
     * The message to fail with when the token is missing, not ours, for another
     * opening, or issued less than MIN_FILL_SECONDS ago; null when it is fine.
     */
    public function formTokenError(JobOpening $opening, mixed $token): ?string
    {
        $retry = 'Please reload the page and try again.';

        if (! is_string($token) || $token === '') {
            return $retry;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable) {
            return $retry;
        }

        if (! is_array($payload) || ($payload['slug'] ?? null) !== $opening->slug || ! is_numeric($payload['issued_at'] ?? null)) {
            return $retry;
        }

        if ((float) now()->format('U.u') - (float) $payload['issued_at'] < self::MIN_FILL_SECONDS) {
            return 'The form was submitted too quickly.';
        }

        return null;
    }

    // ------------------------------------------------------------------- apply

    /**
     * @param  array<string, mixed>  $data  first_name, last_name, email, phone, answers, source
     * @param  array<string, UploadedFile>  $answerFiles  by question key
     */
    public function apply(JobOpening $opening, array $data, array $answerFiles, ?UploadedFile $resume): Applicant
    {
        $opening->loadMissing('store');
        $first = $opening->workflow()->firstOrFail()->firstStage();
        $questions = $this->questionsOf($first);

        $applicant = DB::transaction(function () use ($opening, $first, $questions, $data, $answerFiles, $resume) {
            $email = trim($data['email']);

            $duplicate = Applicant::query()
                ->where('job_opening_id', $opening->id)
                ->where('status', ApplicantStatus::Active->value)
                ->whereRaw('lower(email) = ?', [Str::lower($email)])
                ->exists();

            if ($duplicate) {
                throw new HttpResponseException(response()->json([
                    'message' => 'You already applied for this job. Check your email for your application link.',
                ], 409));
            }

            $token = PortalToken::issue();

            $applicant = Applicant::query()->create([
                'job_opening_id' => $opening->id,
                'hiring_workflow_stage_id' => $first->id,
                'status' => ApplicantStatus::Active,
                'first_name' => trim($data['first_name']),
                'last_name' => trim($data['last_name']),
                'email' => $email,
                'phone' => trim($data['phone']),
                'answers' => $this->cleanAnswers($questions, $data['answers'] ?? []),
                'portal_token' => $token['plain'],
                'portal_token_hash' => $token['hash'],
                'source' => $data['source'] ?? null,
                'stage_entered_at' => now(),
            ]);

            try {
                if ($resume !== null) {
                    $applicant->forceFill([
                        'resume_path' => $this->store($resume, $applicant),
                        'resume_name' => $this->fileName($resume),
                    ]);
                }

                $files = $this->storeAnswerFiles($applicant, $questions, $answerFiles);
                if ($files !== []) {
                    $applicant->answers = array_merge($applicant->answers ?? [], $files);
                }

                $applicant->save();
            } catch (\Throwable $e) {
                Storage::disk(self::DISK)->deleteDirectory($this->directory($applicant));

                throw $e;
            }

            ApplicantTimeline::record($applicant, 'applied', array_filter([
                'source' => $applicant->source,
            ], fn ($value) => $value !== null), 'applicant');

            $this->recordEvent('hiring.v1.applicant.created', [
                'applicant_id' => $applicant->id,
                'job_opening_id' => $opening->id,
                'store_number' => $opening->store->store_number,
            ]);

            $this->notifyStaff($opening, $applicant, 'applicant_created', 'New applicant', "{$applicant->first_name} {$applicant->last_name} applied for {$opening->title}.");

            return $applicant;
        });

        $engine = app(AutomationEngine::class);
        $stageId = $applicant->hiring_workflow_stage_id;

        $engine->fire($applicant, 'entered_stage');

        // An entered_stage automation may have moved the applicant on: the
        // answers belong to the stage they were given on.
        if ($applicant->refresh()->hiring_workflow_stage_id === $stageId) {
            $engine->fire($applicant, 'answers_submitted');
        }

        return $applicant;
    }

    /**
     * What a honeypot hit gets: the normal shape, a link that leads nowhere.
     */
    public function fakePortalUrl(): string
    {
        return rtrim((string) config('services.lc_portal.url'), '/').'/applicant/'.Str::random(40);
    }

    // ------------------------------------------------------------ the portal

    public function findByToken(string $token): Applicant
    {
        return PortalToken::find($token)
            ?? throw new HttpResponseException(response()->json(['message' => 'Not found'], 404));
    }

    /**
     * @return array<string, mixed>
     */
    public function portalPayload(Applicant $applicant): array
    {
        $applicant->load(['opening.store', 'stage', 'bookings.slot', 'documents']);

        $step = $this->nextStep($applicant);

        $payload = [
            'first_name' => $applicant->first_name,
            'opening' => [
                'title' => $applicant->opening->title,
                'store_number' => $applicant->opening->store->store_number,
                'location_label' => $applicant->opening->location_label,
            ],
            'status' => $applicant->status->value,
            'stage' => ['name' => $applicant->stage->name, 'type' => $applicant->stage->type->value],
            'next_step' => $step,
        ];

        if ($step === 'answer_questions') {
            $payload['questions'] = $this->questionsOf($applicant->stage);
            $payload['answers'] = $this->publicAnswers($applicant->answers ?? []);
        }

        $payload['bookings'] = $applicant->bookings
            ->filter(fn ($booking) => $booking->status !== BookingStatus::Cancelled)
            ->sortByDesc('id')
            ->map(fn ($booking) => [
                'id' => $booking->id,
                'status' => $booking->status->value,
                'starts_at' => $booking->slot?->starts_at?->toIso8601String(),
                'ends_at' => $booking->slot?->ends_at?->toIso8601String(),
                'location' => $booking->slot?->location,
            ])
            ->values()
            ->all();

        $payload['documents'] = $applicant->documents
            ->map(fn ($document) => [
                'id' => $document->id,
                'name' => $document->name,
                'status' => $document->status->value,
                'completed_at' => $document->completed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $payload['can_withdraw'] = $applicant->status === ApplicantStatus::Active;

        return $payload;
    }

    public function nextStep(Applicant $applicant): string
    {
        $applicant->loadMissing(['stage', 'bookings.slot', 'documents']);

        $step = match ($applicant->status) {
            ApplicantStatus::Withdrawn => 'withdrawn',
            ApplicantStatus::Rejected => 'closed',
            ApplicantStatus::Hired => 'hired',
            default => null,
        };

        if ($step !== null) {
            return $step;
        }

        return match ($applicant->stage->type) {
            StageType::Collect => $this->needsAnswers($applicant) ? 'answer_questions' : 'waiting',
            StageType::Interview => $applicant->bookings->contains(
                fn ($booking) => $booking->status === BookingStatus::Booked && $booking->slot?->starts_at?->isFuture()
            ) ? 'interview_booked' : 'book_interview',
            StageType::Documents => $applicant->documents->contains(fn ($document) => $document->status !== DocumentStatus::Completed)
                ? 'sign_documents' : 'waiting',
            default => 'waiting',
        };
    }

    /**
     * The applicant must be on a collect stage with questions that are still
     * open: the first stage until answers exist, a later one until the
     * applicant has answered since entering it.
     */
    private function needsAnswers(Applicant $applicant): bool
    {
        if ($this->questionsOf($applicant->stage) === []) {
            return false;
        }

        $first = $applicant->opening()->firstOrFail()->workflow()->firstOrFail()->firstStage();

        if ($first->id === $applicant->stage->id) {
            return empty($applicant->answers);
        }

        // By event id, not by time: several events can share one second.
        $enteredEventId = (int) $applicant->events()
            ->where('type', 'stage_changed')
            ->where('data->to_stage_id', $applicant->stage->id)
            ->max('id');

        return ! $applicant->events()
            ->where('type', 'answers_submitted')
            ->where('id', '>', $enteredEventId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data  answers
     * @param  array<string, UploadedFile>  $answerFiles
     */
    public function submitAnswers(Applicant $applicant, array $data, array $answerFiles): Applicant
    {
        $questions = $this->questionsOf($applicant->stage);
        $stageId = $applicant->hiring_workflow_stage_id;

        DB::transaction(function () use ($applicant, $questions, $data, $answerFiles) {
            $current = $applicant->answers ?? [];
            $new = $this->cleanAnswers($questions, $data['answers'] ?? []);
            $files = $this->storeAnswerFiles($applicant, $questions, $answerFiles);

            foreach ($files as $key => $file) {
                $old = $current[$key] ?? null;
                if (is_array($old) && isset($old['path'])) {
                    Storage::disk(self::DISK)->delete($old['path']);
                }
            }

            $applicant->forceFill(['answers' => array_merge($current, $new, $files)])->save();

            ApplicantTimeline::record($applicant, 'answers_submitted', [
                'stage_id' => $applicant->hiring_workflow_stage_id,
            ], 'applicant');
        });

        // Only while the applicant is still on the stage the answers were given on.
        if ($applicant->refresh()->hiring_workflow_stage_id === $stageId) {
            app(AutomationEngine::class)->fire($applicant, 'answers_submitted');
        }

        return $applicant->refresh();
    }

    public function withdraw(Applicant $applicant): Applicant
    {
        DB::transaction(function () use ($applicant) {
            $applicant->forceFill([
                'status' => ApplicantStatus::Withdrawn,
                'withdrawn_at' => now(),
            ])->save();

            ApplicantTimeline::record($applicant, 'withdrawn', [], 'applicant');

            app(InterviewService::class)->cancelFutureBookings($applicant, 'withdrawn', 'applicant');

            $opening = $applicant->opening()->with('store')->firstOrFail();
            $this->notifyStaff($opening, $applicant, 'applicant_withdrew', 'Applicant withdrew', "{$applicant->first_name} {$applicant->last_name} withdrew from {$opening->title}.");
        });

        return $applicant->refresh();
    }

    // ------------------------------------------------------------- questions

    /**
     * @return array<int, array<string, mixed>>
     */
    public function questionsOf(?HiringWorkflowStage $stage): array
    {
        if ($stage === null || $stage->type !== StageType::Collect) {
            return [];
        }

        return array_values($stage->settings['questions'] ?? []);
    }

    /**
     * Laravel rules for `answers.*` and `answers_files.*` from a stage's questions.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<string, mixed>
     */
    public function questionRules(array $questions): array
    {
        $fileKeys = $this->fileKeys($questions);

        $rules = [
            'answers' => ['nullable', 'array'],
            // Only the stage's file questions may carry a file.
            'answers_files' => ['nullable', 'array', $fileKeys === [] ? 'max:0' : 'array:'.implode(',', $fileKeys)],
        ];

        foreach ($questions as $question) {
            $key = $question['key'];
            $type = QuestionType::from($question['type']);
            $presence = ($question['required'] ?? false) ? ['required'] : ['nullable'];
            $options = array_map('strval', $question['options'] ?? []);

            if ($type === QuestionType::File) {
                $rules["answers_files.{$key}"] = [...$presence, 'file', 'mimes:'.implode(',', self::FILE_TYPES), 'max:'.self::FILE_MAX_KB];

                continue;
            }

            $rules["answers.{$key}"] = [...$presence, ...match ($type) {
                QuestionType::Text => ['string', 'max:1000'],
                QuestionType::Textarea => ['string', 'max:5000'],
                QuestionType::Select => ['string', Rule::in($options)],
                QuestionType::Multiselect => ['array'],
                QuestionType::YesNo => ['string', Rule::in(['yes', 'no'])],
                QuestionType::Number => ['numeric'],
                QuestionType::Date => ['date_format:Y-m-d'],
                QuestionType::Email => ['email', 'max:255'],
                QuestionType::Phone => [self::phoneRule()],
            }];

            if ($type === QuestionType::Multiselect) {
                $rules["answers.{$key}.*"] = ['string', Rule::in($options)];
            }
        }

        return $rules;
    }

    /**
     * 7 to 20 digits once everything that is not a digit is stripped.
     */
    public static function phoneRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $digits = strlen(preg_replace('/\D+/', '', (string) $value));

            if (! is_string($value) || $digits < 7 || $digits > 20) {
                $fail('The :attribute must be a valid phone number.');
            }
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, string>
     */
    private function fileKeys(array $questions): array
    {
        return array_values(array_map(
            fn ($question) => (string) $question['key'],
            array_filter($questions, fn ($question) => $question['type'] === QuestionType::File->value),
        ));
    }

    /**
     * Only the keys the stage asks for, trimmed; file questions are handled apart.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function cleanAnswers(array $questions, array $answers): array
    {
        $clean = [];

        foreach ($questions as $question) {
            $key = $question['key'];

            if ($question['type'] === QuestionType::File->value || ! array_key_exists($key, $answers)) {
                continue;
            }

            $value = $answers[$key];
            $clean[$key] = is_string($value) ? trim($value) : $value;
        }

        return $clean;
    }

    /**
     * File answers come back as their name only, never the storage path.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function publicAnswers(array $answers): array
    {
        return array_map(
            fn ($value) => is_array($value) && array_key_exists('path', $value) ? ['name' => $value['name'] ?? null] : $value,
            $answers,
        );
    }

    // ----------------------------------------------------------------- files

    /**
     * Stores the files of the stage's file questions; any other key is ignored,
     * so a file can never take the place of a typed answer.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @param  array<string, UploadedFile>  $files
     * @return array<string, array{path: string, name: string}>
     */
    private function storeAnswerFiles(Applicant $applicant, array $questions, array $files): array
    {
        $stored = [];

        foreach (array_intersect_key($files, array_flip($this->fileKeys($questions))) as $key => $file) {
            $stored[$key] = ['path' => $this->store($file, $applicant), 'name' => $this->fileName($file)];
        }

        return $stored;
    }

    private function store(UploadedFile $file, Applicant $applicant): string
    {
        return (string) $file->store($this->directory($applicant), self::DISK);
    }

    private function directory(Applicant $applicant): string
    {
        return "applicant-files/{$applicant->id}";
    }

    private function fileName(UploadedFile $file): string
    {
        return Str::limit($file->getClientOriginalName(), 200, '');
    }

    // ---------------------------------------------------------------- outbox

    private function notifyStaff(JobOpening $opening, Applicant $applicant, string $type, string $title, string $body): void
    {
        $this->recordEvent('notifications.v1.notification.role.send', [
            'channels' => ['web'],
            'roles' => ['Hiring Manager', 'Hiring Specialist'],
            'stores' => [$opening->store->store_number],
            'payload' => [
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'action_url' => "/operations/recruiting?applicant={$applicant->id}",
            ],
        ]);
    }

    private function recordEvent(string $subject, array $data): void
    {
        $factory = app(HiringEventFactory::class);
        $outbox = app(HiringOutboxService::class);

        $envelope = $factory->make($subject, $data);
        $row = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }
}
