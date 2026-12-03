<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\InterviewSlotGlobalIndexRequest;
use App\Http\Requests\Api\V1\Hiring\InterviewSlotIndexRequest;
use App\Http\Requests\Api\V1\Hiring\InterviewSlotStoreRequest;
use App\Http\Requests\Api\V1\Hiring\InterviewSlotUpdateRequest;
use App\Models\InterviewSlot;
use App\Services\Hiring\InterviewService;
use Illuminate\Http\JsonResponse;

class InterviewSlotController extends Controller
{
    public function __construct(private readonly InterviewService $service) {}

    public function index(InterviewSlotIndexRequest $request, string $storeNumber): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        return $this->list([$store->id], $request->validated());
    }

    public function indexGlobal(InterviewSlotGlobalIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $storeIds = collect($filters['storeIds'] ?? [])
            ->map(fn (string $number) => $this->service->resolveStoreByNumber($number)->id)
            ->all();

        return $this->list($storeIds, $filters);
    }

    /**
     * One slot or a series: always answers with the list of slots created.
     */
    public function store(InterviewSlotStoreRequest $request, string $storeNumber): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);
        $slots = $this->service->createSlots($store, $request->validated());

        return response()->json(['data' => $slots->map(fn (InterviewSlot $slot) => $this->service->slotPayload($slot))->all()], 201);
    }

    public function update(InterviewSlotUpdateRequest $request, string $storeNumber, InterviewSlot $slot): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);
        $this->assertInStore($slot, $store->id);

        $slot = $this->service->updateSlot($store, $slot, $request->validated());

        return response()->json(['data' => $this->service->slotPayload($this->service->loadSlot($slot))]);
    }

    public function destroy(string $storeNumber, InterviewSlot $slot): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);
        $this->assertInStore($slot, $store->id);

        $this->service->deleteSlot($slot);

        return response()->json(['message' => 'Deleted']);
    }

    private function list(array $storeIds, array $filters): JsonResponse
    {
        $slots = $this->service->listSlots($storeIds, $filters);

        return response()->json(['data' => $slots->map(fn (InterviewSlot $slot) => $this->service->slotPayload($slot))->all()]);
    }

    private function assertInStore(InterviewSlot $slot, int $storeId): void
    {
        if ((int) $slot->store_id !== $storeId) {
            InterviewService::notFound();
        }
    }
}
