<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\InterviewBookingStoreRequest;
use App\Models\Applicant;
use App\Models\InterviewBooking;
use App\Models\InterviewSlot;
use App\Services\Hiring\InterviewService;
use App\Services\Hiring\PortalToken;
use Illuminate\Http\JsonResponse;

/**
 * The applicant's interview self-booking. The portal token in the path is the
 * only credential.
 */
class PublicInterviewController extends Controller
{
    public function __construct(private readonly InterviewService $service) {}

    public function slots(string $token): JsonResponse
    {
        $applicant = $this->applicant($token);
        $this->service->assertCanSchedule($applicant);

        return response()->json([
            'data' => $this->service->availableSlots($applicant)->map(fn (InterviewSlot $slot) => [
                'id' => $slot->id,
                'starts_at' => $slot->starts_at->toIso8601ZuluString(),
                'ends_at' => $slot->ends_at->toIso8601ZuluString(),
                'location' => $slot->location,
            ])->all(),
            'timezone' => InterviewService::timezone(),
        ]);
    }

    public function book(InterviewBookingStoreRequest $request, string $token): JsonResponse
    {
        $applicant = $this->applicant($token);
        $this->service->assertCanSchedule($applicant);

        $slot = InterviewSlot::query()->findOrFail($request->validated('interview_slot_id'));
        $booking = $this->service->book($applicant, $slot, 'applicant', null, true);

        return response()->json(['data' => $this->booking($booking)], 201);
    }

    public function cancel(string $token, InterviewBooking $booking): JsonResponse
    {
        $applicant = $this->applicant($token);

        $booking = $this->service->cancelByApplicant($applicant, $booking);

        return response()->json(['data' => $this->booking($booking)]);
    }

    private function applicant(string $token): Applicant
    {
        return PortalToken::find($token) ?? InterviewService::notFound();
    }

    /**
     * @return array<string, mixed>
     */
    private function booking(InterviewBooking $booking): array
    {
        $booking->loadMissing('slot');

        return [
            'id' => $booking->id,
            'status' => $booking->status->value,
            'starts_at' => $booking->slot->starts_at->toIso8601ZuluString(),
            'ends_at' => $booking->slot->ends_at->toIso8601ZuluString(),
            'location' => $booking->slot->location,
        ];
    }
}
