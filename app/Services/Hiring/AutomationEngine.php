<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\AutomationTrigger;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\HiringAutomation;
use App\Models\HiringAutomationRun;
use App\Models\HiringWorkflowStage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the automations of an applicant's current stage. fire() is what the
 * rest of the feature calls when something happens (entered a stage, answers
 * submitted, interview booked...); the `hiring:run-automations` command calls
 * runDue() and runIdle() for delayed and idle automations.
 *
 * It never throws to the caller: a failing automation is recorded on its run
 * row and the applicant's timeline. Automations that move applicants fire the
 * next stage's automations through ApplicantPipelineService::moveTo(), so the
 * nesting depth is capped (a stage that sends applicants back and forth would
 * otherwise never stop).
 *
 * Instance methods: resolve with app(AutomationEngine::class) so it can be mocked.
 */
class AutomationEngine
{
    public const MAX_DEPTH = 10;

    private const GUARD_ERROR = 'Stopped: automations triggered each other more than 10 times in a row.';

    private static int $depth = 0;

    public function fire(Applicant $applicant, string $trigger, array $context = []): void
    {
        if ($trigger === AutomationTrigger::Idle->value) {
            return;
        }

        try {
            $applicant->refresh();

            if ($applicant->status !== ApplicantStatus::Active) {
                return;
            }

            $stageId = $applicant->hiring_workflow_stage_id;

            $automations = HiringAutomation::query()
                ->where('hiring_workflow_stage_id', $stageId)
                ->where('trigger', $trigger)
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            if ($automations->isEmpty()) {
                return;
            }

            if (self::$depth >= self::MAX_DEPTH) {
                foreach ($automations as $automation) {
                    $this->recordLoopGuard($automation, $applicant);
                }

                return;
            }

            self::$depth++;

            try {
                foreach ($automations as $automation) {
                    // A move or reject by an earlier automation ends this stage's list.
                    if ($applicant->hiring_workflow_stage_id !== $stageId || $applicant->status !== ApplicantStatus::Active) {
                        break;
                    }

                    $this->handle($automation, $applicant, $context);
                }
            } finally {
                self::$depth--;
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Runs a delayed run that has come due. Returns 'done', 'failed' or 'skipped'.
     */
    public function runDue(HiringAutomationRun $run): string
    {
        $claimedRun = false;

        try {
            $claimed = HiringAutomationRun::query()
                ->whereKey($run->id)
                ->whereNull('ran_at')
                ->update(['ran_at' => now()]);

            if ($claimed === 0) {
                return 'skipped';
            }

            $claimedRun = true;

            $run->refresh();
            $automation = $run->automation()->first();
            $applicant = $run->applicant()->first();

            if (! $automation || ! $applicant
                || ! $automation->is_active
                || $applicant->status !== ApplicantStatus::Active
                || $applicant->hiring_workflow_stage_id !== $automation->hiring_workflow_stage_id
                || ! $applicant->stage_entered_at?->equalTo($run->stage_entered_at)) {
                $run->update(['result' => 'skipped']);

                return 'skipped';
            }

            self::$depth++;

            try {
                return $this->execute($automation, $applicant, $run, []);
            } finally {
                self::$depth--;
            }
        } catch (Throwable $e) {
            report($e);

            // The run was taken (ran_at set) before anything ran: do not leave
            // it without a result.
            if ($claimedRun) {
                try {
                    HiringAutomationRun::query()->whereKey($run->id)->update([
                        'result' => 'failed',
                        'error' => Str::limit($e->getMessage(), 1000, ''),
                    ]);
                } catch (Throwable $inner) {
                    report($inner);
                }
            }

            return 'failed';
        }
    }

    /**
     * Runs an idle automation for an applicant that has sat in its stage long
     * enough. Once per stage entry: false when it already ran or its conditions
     * do not match.
     */
    public function runIdle(HiringAutomation $automation, Applicant $applicant): bool
    {
        try {
            if ($applicant->status !== ApplicantStatus::Active
                || $applicant->hiring_workflow_stage_id !== $automation->hiring_workflow_stage_id
                || ! AutomationConditions::passes($automation->conditions, $applicant)) {
                return false;
            }

            try {
                $run = HiringAutomationRun::query()->create([
                    'hiring_automation_id' => $automation->id,
                    'applicant_id' => $applicant->id,
                    'stage_entered_at' => $applicant->stage_entered_at,
                    'due_at' => now(),
                    'ran_at' => now(),
                ]);
            } catch (QueryException) {
                return false;
            }

            self::$depth++;

            try {
                $this->execute($automation, $applicant, $run, []);
            } finally {
                self::$depth--;
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function handle(HiringAutomation $automation, Applicant $applicant, array $context): void
    {
        try {
            if (! AutomationConditions::passes($automation->conditions, $applicant)) {
                return;
            }

            if ($automation->delay_minutes > 0) {
                HiringAutomationRun::query()->firstOrCreate([
                    'hiring_automation_id' => $automation->id,
                    'applicant_id' => $applicant->id,
                    'stage_entered_at' => $applicant->stage_entered_at,
                ], [
                    'due_at' => now()->addMinutes($automation->delay_minutes),
                ]);

                return;
            }

            $run = HiringAutomationRun::query()->updateOrCreate([
                'hiring_automation_id' => $automation->id,
                'applicant_id' => $applicant->id,
                'stage_entered_at' => $applicant->stage_entered_at,
            ], [
                'due_at' => now(),
                'ran_at' => now(),
                'result' => null,
                'error' => null,
            ]);

            $this->execute($automation, $applicant, $run, $context);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Runs the actions in order, then closes the run row and logs the timeline event.
     */
    private function execute(HiringAutomation $automation, Applicant $applicant, HiringAutomationRun $run, array $context): string
    {
        $outcomes = [];
        $errors = [];

        foreach ((array) $automation->actions as $action) {
            $type = (string) ($action['type'] ?? '');

            try {
                $error = $this->runAction((array) $action, $applicant, $context);
            } catch (Throwable $e) {
                report($e);
                $error = $e->getMessage();
            }

            $outcomes[] = array_filter([
                'type' => $type,
                'result' => $error === null ? 'done' : 'failed',
                'error' => $error,
            ], fn ($value) => $value !== null);

            if ($error !== null) {
                $errors[] = "{$type}: {$error}";
            }
        }

        $result = $errors === [] ? 'done' : 'failed';

        // A nested fire that hit the loop guard may have marked this very row
        // (same automation, same stage entry) failed: keep that mark.
        if ($run->refresh()->error !== self::GUARD_ERROR) {
            $run->update([
                'result' => $result,
                'error' => $errors === [] ? null : implode('; ', $errors),
            ]);
        }

        ApplicantTimeline::record($applicant, 'automation_ran', array_filter([
            'automation_id' => $automation->id,
            'name' => $automation->name,
            'trigger' => $automation->trigger->value,
            'actions' => $outcomes,
            'result' => $result,
            'error' => $errors === [] ? null : implode('; ', $errors),
        ], fn ($value) => $value !== null));

        return $result;
    }

    /**
     * @return string|null the error, null when the action worked
     */
    private function runAction(array $action, Applicant $applicant, array $context): ?string
    {
        switch ($action['type'] ?? null) {
            case 'move_to_stage':
                $workflowId = $applicant->stage()->value('hiring_workflow_id');
                $stage = HiringWorkflowStage::query()
                    ->where('hiring_workflow_id', $workflowId)
                    ->find($action['stage_id'] ?? 0);

                if (! $stage) {
                    return 'The stage no longer exists in this workflow.';
                }

                app(ApplicantPipelineService::class)->moveTo($applicant, $stage, 'system');

                return null;

            case 'reject':
                app(ApplicantPipelineService::class)->reject(
                    $applicant,
                    trim((string) ($action['reason'] ?? '')) ?: 'Rejected by automation',
                    'system',
                );

                return null;

            case 'send_email':
                $template = MessageTemplate::query()->find($action['message_template_id'] ?? 0);

                if (! $template) {
                    return 'The message template no longer exists.';
                }

                app(ApplicantMailer::class)->send($applicant, $template, $context);

                return null;

            case 'notify_roles':
                $this->notifyRoles($action, $applicant, $context);

                return null;

            case 'assign_owner':
                $user = User::query()->find($action['user_id'] ?? 0);

                if (! $user) {
                    return 'The user no longer exists.';
                }

                $from = $applicant->owner_user_id ? User::query()->find($applicant->owner_user_id) : null;
                $applicant->forceFill(['owner_user_id' => $user->id])->save();
                ApplicantTimeline::record($applicant, 'owner_changed', [
                    'from_user_id' => $from?->id,
                    'from_name' => $from?->name,
                    'to_user_id' => $user->id,
                    'to_name' => $user->name,
                ]);

                return null;

            case 'send_documents':
                app(ApplicantDocumentService::class)->send($applicant, array_values((array) ($action['document_template_ids'] ?? [])));

                return null;

            default:
                return 'Unknown action type.';
        }
    }

    private function notifyRoles(array $action, Applicant $applicant, array $context): void
    {
        $roles = array_values(array_filter((array) ($action['roles'] ?? []), fn ($role) => is_string($role) && trim($role) !== ''));

        if ($roles === []) {
            throw new \RuntimeException('No roles to notify.');
        }

        $title = MergeFields::render((string) ($action['title'] ?? ''), $applicant, $context, false);
        $body = MergeFields::render((string) ($action['body'] ?? ''), $applicant, $context, false);

        $this->recordEvent('notifications.v1.notification.role.send', [
            'channels' => ['web'],
            'roles' => $roles,
            'stores' => [(string) $applicant->opening()->first()?->store()->value('store_number')],
            'payload' => [
                'type' => 'applicant_automation',
                'title' => $title !== '' ? $title : 'Applicant update',
                'body' => $body,
                'action_url' => "/operations/recruiting?applicant={$applicant->id}",
            ],
        ]);
    }

    private function recordLoopGuard(HiringAutomation $automation, Applicant $applicant): void
    {
        $error = self::GUARD_ERROR;

        HiringAutomationRun::query()->updateOrCreate([
            'hiring_automation_id' => $automation->id,
            'applicant_id' => $applicant->id,
            'stage_entered_at' => $applicant->stage_entered_at,
        ], [
            'due_at' => now(),
            'ran_at' => now(),
            'result' => 'failed',
            'error' => $error,
        ]);

        ApplicantTimeline::record($applicant, 'automation_ran', [
            'automation_id' => $automation->id,
            'name' => $automation->name,
            'trigger' => $automation->trigger->value,
            'actions' => [],
            'result' => 'failed',
            'error' => $error,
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
