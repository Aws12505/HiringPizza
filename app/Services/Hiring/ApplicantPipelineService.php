<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\AutomationTrigger;
use App\Enums\DocumentStatus;
use App\Enums\StageType;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\HiringWorkflowStage;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use Illuminate\Support\Facades\DB;

/**
 * Moves an applicant through its workflow. Every stage change in the feature
 * (staff drag, automation, hire, reject, withdraw-by-stage) goes through
 * moveTo(): it keeps status, timestamps, timeline, outbox and automations in
 * step.
 */
class ApplicantPipelineService
{
    public function __construct(private readonly AutomationEngine $automations) {}

    public function moveTo(
        Applicant $applicant,
        HiringWorkflowStage $to,
        string $actor,
        ?int $userId = null,
        ?string $reason = null,
    ): Applicant {
        DB::transaction(function () use ($applicant, $to, $actor, $userId, $reason) {
            $from = $applicant->stage()->first();
            $now = now();

            $attributes = [
                'hiring_workflow_stage_id' => $to->id,
                'stage_entered_at' => $now,
                'status' => ApplicantStatus::Active,
                'hired_at' => null,
                'rejected_at' => null,
                'rejected_reason' => null,
            ];

            if ($to->type === StageType::Hired) {
                $attributes['status'] = ApplicantStatus::Hired;
                $attributes['hired_at'] = $now;
            } elseif ($to->type === StageType::Rejected) {
                $attributes['status'] = ApplicantStatus::Rejected;
                $attributes['rejected_at'] = $now;
                $attributes['rejected_reason'] = $reason;
            }

            $applicant->forceFill($attributes)->save();
            $applicant->setRelation('stage', $to);

            ApplicantTimeline::record($applicant, 'stage_changed', array_filter([
                'from_stage_id' => $from?->id,
                'from_stage' => $from?->name,
                'to_stage_id' => $to->id,
                'to_stage' => $to->name,
                'reason' => $reason,
            ], fn ($value) => $value !== null), $actor, $userId);

            if ($to->type === StageType::Rejected) {
                ApplicantTimeline::record($applicant, 'rejected', array_filter([
                    'reason' => $reason,
                ], fn ($value) => $value !== null), $actor, $userId);
            }

            // A closed application keeps no interview place: free the slot.
            if (in_array($to->type, [StageType::Rejected, StageType::Hired], true)) {
                app(InterviewService::class)->cancelFutureBookings(
                    $applicant,
                    $to->type === StageType::Rejected ? 'rejected' : 'hired',
                    $actor,
                    $userId,
                );
            }

            $this->recordEvent('hiring.v1.applicant.stage_changed', [
                'applicant_id' => $applicant->id,
                'job_opening_id' => $applicant->job_opening_id,
                'store_number' => $applicant->opening()->first()?->store()->value('store_number'),
                'from_stage_id' => $from?->id,
                'to_stage_id' => $to->id,
                'to_stage_type' => $to->type->value,
                'status' => $applicant->status->value,
                'actor' => $actor,
            ]);
        });

        if ($to->type === StageType::Documents) {
            $this->sendStageDocuments($applicant, $to, $userId);
        }

        $this->automations->fire($applicant, AutomationTrigger::EnteredStage->value);

        return $applicant;
    }

    /**
     * Moves the applicant to its workflow's rejected stage.
     */
    public function reject(Applicant $applicant, string $reason, string $actor, ?int $userId = null): Applicant
    {
        $workflow = $applicant->opening()->firstOrFail()->workflow()->firstOrFail();
        $rejected = $workflow->rejectedStage() ?? throw new \RuntimeException('The workflow has no rejected stage.');

        return $this->moveTo($applicant, $rejected, $actor, $userId, $reason);
    }

    /**
     * A documents stage sends its document templates on entry, except the
     * ones the applicant already completed (moving back and forth does not ask
     * them to sign twice). Runs before the stage's automations so a "your
     * paperwork is ready" email finds the documents in place.
     */
    private function sendStageDocuments(Applicant $applicant, HiringWorkflowStage $stage, ?int $userId): void
    {
        $templateIds = array_map('intval', (array) ($stage->settings['document_template_ids'] ?? []));
        $completed = $applicant->documents()
            ->where('status', DocumentStatus::Completed->value)
            ->pluck('document_template_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $toSend = array_values(array_diff($templateIds, $completed));

        if ($toSend !== []) {
            app(ApplicantDocumentService::class)->send($applicant, $toSend, $userId);
        }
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
