<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OpeningStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\JobOpeningIndexRequest;
use App\Http\Requests\Api\V1\Hiring\JobOpeningSaveRequest;
use App\Http\Requests\Api\V1\Hiring\JobOpeningStatusRequest;
use App\Models\JobOpening;
use App\Services\Hiring\JobOpeningService;
use Illuminate\Http\JsonResponse;

class JobOpeningController extends Controller
{
    public function __construct(private readonly JobOpeningService $service) {}

    public function index(JobOpeningIndexRequest $request, string $storeNumber): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        return response()->json($this->service->index($store, [], $request->validated()));
    }

    public function indexGlobal(JobOpeningIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $storeIds = collect($filters['storeIds'] ?? [])
            ->map(fn (string $number) => $this->service->resolveStoreByNumber($number)->id)
            ->all();

        return response()->json($this->service->index(null, $storeIds, $filters));
    }

    public function store(JobOpeningSaveRequest $request, string $storeNumber): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        return response()->json(['data' => $this->service->create($store, $request->validated())], 201);
    }

    public function show(string $storeNumber, JobOpening $opening): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        if ($opening->store_id !== $store->id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json(['data' => $this->service->show($opening)]);
    }

    public function update(JobOpeningSaveRequest $request, string $storeNumber, JobOpening $opening): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        if ($opening->store_id !== $store->id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json(['data' => $this->service->update($opening, $request->validated())]);
    }

    public function status(JobOpeningStatusRequest $request, string $storeNumber, JobOpening $opening): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        if ($opening->store_id !== $store->id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $status = OpeningStatus::from($request->validated('status'));

        return response()->json(['data' => $this->service->setStatus($opening, $status)]);
    }
}
