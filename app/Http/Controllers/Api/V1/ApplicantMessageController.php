<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Hiring\SendApplicantMessageRequest;
use App\Models\Applicant;
use App\Models\MessageTemplate;
use App\Models\Store;
use App\Services\Hiring\ApplicantMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class ApplicantMessageController extends Controller
{
    public function __construct(private readonly ApplicantMailer $mailer) {}

    /**
     * Emails the applicant a saved template or a message written on the spot.
     */
    public function send(SendApplicantMessageRequest $request, string $storeId, int $applicant): JsonResponse
    {
        $applicant = $this->findApplicant($storeId, $applicant);

        if (! $applicant) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if (trim((string) $applicant->email) === '') {
            return $this->noEmail();
        }

        if ($request->filled('message_template_id')) {
            $this->mailer->send($applicant, MessageTemplate::query()->findOrFail($request->integer('message_template_id')), [], Auth::id());
        } else {
            $this->mailer->sendRaw($applicant, $request->string('subject')->toString(), $request->string('body')->toString(), Auth::id());
        }

        return response()->json(['data' => ['sent' => true, 'email' => $applicant->email]]);
    }

    /**
     * Emails the applicant their private link to the applicant portal.
     */
    public function portalLink(string $storeId, int $applicant): JsonResponse
    {
        $applicant = $this->findApplicant($storeId, $applicant);

        if (! $applicant) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if (trim((string) $applicant->email) === '') {
            return $this->noEmail();
        }

        $this->mailer->sendRaw(
            $applicant,
            'Your application link',
            '<p>Hi {{first_name}},</p>'
                .'<p>Here is the link to follow your application for {{opening}}: '
                .'<a href="{{portal_link}}">{{portal_link}}</a></p>'
                .'<p>You can use it to check where you are, answer questions and book an interview.</p>',
            Auth::id(),
        );

        return response()->json(['data' => ['sent' => true, 'email' => $applicant->email]]);
    }

    /**
     * The applicant, only when it applied to an opening of this store.
     */
    private function findApplicant(string $storeNumber, int $applicantId): ?Applicant
    {
        $store = Store::query()->where('store_number', $storeNumber)->first();

        if (! $store) {
            return null;
        }

        return Applicant::query()
            ->whereKey($applicantId)
            ->whereHas('opening', fn ($query) => $query->where('store_id', $store->id))
            ->first();
    }

    private function noEmail(): JsonResponse
    {
        return response()->json([
            'message' => 'This applicant has no email address.',
            'errors' => ['email' => ['This applicant has no email address.']],
        ], 422);
    }
}
