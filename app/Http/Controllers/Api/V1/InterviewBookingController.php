<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\InterviewBookingOutcomeRequest;
use App\Http\Requests\Api\V1\Hiring\InterviewBookingStoreRequest;
use App\Models\Applicant;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Services\Hiring\InterviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class InterviewBookingController extends Controller
{
    public function __construct(private readonly InterviewService $service) {}

    /**
     * Staff books (or reschedules) an applicant into a slot, in any stage.
     */
    public function store(InterviewBookingStoreRequest $request, string $storeNumber, Applicant $applicant): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        if ((int) $applicant->opening()->value('store_id') !== $store->id) {
            InterviewService::notFound();
        }

        $slot = InterviewSlot::query()->findOrFail($request->validated('interview_slot_id'));
        $booking = $this->service->book($applicant, $slot, 'user', Auth::id());

        return response()->json(['data' => $this->service->bookingPayload($booking)], 201);
    }

    public function outcome(InterviewBookingOutcomeRequest $request, string $storeNumber, InterviewBooking $booking): JsonResponse
    {
        $store = $this->service->resolveStoreByNumber($storeNumber);

        if ((int) $booking->slot()->value('store_id') !== $store->id) {
            InterviewService::notFound();
        }

        $booking = $this->service->recordOutcome(
            $booking,
            BookingStatus::from($request->validated('status')),
            $request->validated('note'),
            Auth::id(),
        );

        return response()->json(['data' => $this->service->bookingPayload($booking)]);
    }
}
