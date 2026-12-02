<?php

namespace App\Services\Hiring;

use App\Models\Applicant;
use App\Models\ApplicantEvent;

/**
 * The applicant's activity log (`applicant_events`). Every write that matters
 * to a recruiter goes through here so `last_activity_at` stays truthful.
 */
class ApplicantTimeline
{
    public static function record(
        Applicant $applicant,
        string $type,
        array $data = [],
        string $actor = 'system',
        ?int $userId = null,
    ): ApplicantEvent {
        $event = ApplicantEvent::query()->create([
            'applicant_id' => $applicant->id,
            'type' => $type,
            'actor' => $actor,
            'user_id' => $userId,
            'data' => $data === [] ? null : $data,
        ]);

        $applicant->forceFill(['last_activity_at' => now()])->save();

        return $event;
    }
}
