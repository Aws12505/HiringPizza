<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\ApplicantEvent;
use App\Models\HiringWorkflowStage;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What staff do to an applicant: move, reject, note, assign. Stage changes go
 * through ApplicantPipelineService, which owns status, timeline, outbox and
 * automations.
 */
class ApplicantActionService
{
    public function __construct(private readonly ApplicantPipelineService $pipeline) {}

    public function move(Applicant $applicant, int $stageId): Applicant
    {
        $this->ensureCanChangeStage($applicant);

        $stage = HiringWorkflowStage::query()
            ->where('hiring_workflow_id', $applicant->opening()->value('hiring_workflow_id'))
            ->find($stageId);

        if (! $stage) {
            throw ValidationException::withMessages(['stage_id' => 'That stage is not part of this applicant\'s workflow.']);
        }

        if ($stage->type === StageType::Hired) {
            throw ValidationException::withMessages(['stage_id' => 'Use hire to move an applicant to the hired stage.']);
        }

        if ($stage->type === StageType::Rejected) {
            throw ValidationException::withMessages(['stage_id' => 'Use reject, with a reason, to move an applicant to the rejected stage.']);
        }

        if ($stage->id === $applicant->hiring_workflow_stage_id && $applicant->status === ApplicantStatus::Active) {
            return $applicant;
        }

        return $this->pipeline->moveTo($applicant, $stage, 'user', Auth::id());
    }

    public function reject(Applicant $applicant, string $reason): Applicant
    {
        if ($applicant->status !== ApplicantStatus::Active) {
            throw ValidationException::withMessages(['reason' => "The applicant is already {$applicant->status->value}."]);
        }

        return $this->pipeline->reject($applicant, $reason, 'user', Auth::id());
    }

    public function note(Applicant $applicant, string $body): ApplicantEvent
    {
        return DB::transaction(
            fn () => ApplicantTimeline::record($applicant, 'note', ['body' => $body], 'user', Auth::id())
        );
    }

    public function setOwner(Applicant $applicant, ?int $userId): Applicant
    {
        if ($applicant->owner_user_id === $userId) {
            return $applicant;
        }

        return DB::transaction(function () use ($applicant, $userId) {
            $from = $applicant->owner_user_id ? User::query()->find($applicant->owner_user_id) : null;
            $to = $userId ? User::query()->find($userId) : null;

            $applicant->forceFill(['owner_user_id' => $userId])->save();

            ApplicantTimeline::record($applicant, 'owner_changed', [
                'from_user_id' => $from?->id,
                'from_name' => $from?->name,
                'to_user_id' => $to?->id,
                'to_name' => $to?->name,
            ], 'user', Auth::id());

            return $applicant;
        });
    }

    /**
     * Hired applicants are an employee now and withdrawn ones left on their
     * own; only active and rejected (reopening) applicants can be moved.
     */
    private function ensureCanChangeStage(Applicant $applicant): void
    {
        if (in_array($applicant->status, [ApplicantStatus::Hired, ApplicantStatus::Withdrawn], true)) {
            throw ValidationException::withMessages(['stage_id' => "The applicant is already {$applicant->status->value}."]);
        }
    }
}
