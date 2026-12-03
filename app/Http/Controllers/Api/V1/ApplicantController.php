<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\ApplicantIndexRequest;
use App\Http\Requests\Api\V1\Hiring\ApplicantMoveRequest;
use App\Http\Requests\Api\V1\Hiring\ApplicantNoteRequest;
use App\Http\Requests\Api\V1\Hiring\ApplicantOwnerRequest;
use App\Http\Requests\Api\V1\Hiring\ApplicantRejectRequest;
use App\Models\Applicant;
use App\Services\Hiring\ApplicantActionService;
use App\Services\Hiring\ApplicantQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class ApplicantController extends Controller
{
    public function __construct(
        private readonly ApplicantQueryService $queries,
        private readonly ApplicantActionService $actions,
    ) {}

    public function index(ApplicantIndexRequest $request, string $storeNumber): JsonResponse
    {
        $store = $this->queries->resolveStoreByNumber($storeNumber);

        return response()->json($this->queries->index($store, [], $request->validated()));
    }

    public function indexGlobal(ApplicantIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $storeIds = collect($filters['storeIds'] ?? [])
            ->map(fn (string $number) => $this->queries->resolveStoreByNumber($number)->id)
            ->all();

        return response()->json($this->queries->index(null, $storeIds, $filters));
    }

    public function show(string $storeNumber, Applicant $applicant): JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        return response()->json(['data' => $this->queries->detail($applicant)]);
    }

    public function move(ApplicantMoveRequest $request, string $storeNumber, Applicant $applicant): JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $applicant = $this->actions->move($applicant, (int) $request->validated('stage_id'));

        return response()->json(['data' => $this->queries->detail($applicant)]);
    }

    public function reject(ApplicantRejectRequest $request, string $storeNumber, Applicant $applicant): JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $applicant = $this->actions->reject($applicant, $request->validated('reason'));

        return response()->json(['data' => $this->queries->detail($applicant)]);
    }

    public function note(ApplicantNoteRequest $request, string $storeNumber, Applicant $applicant): JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $event = $this->actions->note($applicant, $request->validated('body'));

        return response()->json(['data' => $this->queries->event($event->load('user:id,name'))], 201);
    }

    public function owner(ApplicantOwnerRequest $request, string $storeNumber, Applicant $applicant): JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $applicant = $this->actions->setOwner($applicant, $request->validated('user_id'));

        return response()->json(['data' => $this->queries->detail($applicant)]);
    }

    public function resume(string $storeNumber, Applicant $applicant): Response|JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $disk = Storage::disk('local');

        if (! $applicant->resume_path || ! $disk->exists($applicant->resume_path)) {
            return $this->notFound();
        }

        return $disk->download($applicant->resume_path, $applicant->resume_name ?: basename($applicant->resume_path));
    }

    /**
     * A file the applicant uploaded as an answer (stored as {path, name} on the
     * private disk, under the applicant's own folder).
     */
    public function answerFile(string $storeNumber, Applicant $applicant, string $key): Response|JsonResponse
    {
        if (! $this->belongsToStore($storeNumber, $applicant)) {
            return $this->notFound();
        }

        $file = ($applicant->answers ?? [])[$key] ?? null;
        $path = is_array($file) ? ($file['path'] ?? null) : null;
        $disk = Storage::disk('local');

        if (! is_string($path) || ! str_starts_with($path, 'applicant-files/'.$applicant->id.'/') || ! $disk->exists($path)) {
            return $this->notFound();
        }

        return $disk->download($path, $file['name'] ?? basename($path));
    }

    private function belongsToStore(string $storeNumber, Applicant $applicant): bool
    {
        $store = $this->queries->resolveStoreByNumber($storeNumber);

        return (int) $applicant->opening()->value('store_id') === (int) $store->id;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found'], 404);
    }
}
