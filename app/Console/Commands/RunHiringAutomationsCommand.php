<?php

namespace App\Console\Commands;

use App\Enums\ApplicantStatus;
use App\Enums\AutomationTrigger;
use App\Models\Applicant;
use App\Models\HiringAutomation;
use App\Models\HiringAutomationRun;
use App\Services\Hiring\AutomationEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunHiringAutomationsCommand extends Command
{
    protected $signature = 'hiring:run-automations {--chunk=100}';

    protected $description = 'Run delayed hiring automations that came due and idle automations for applicants waiting too long';

    public function handle(AutomationEngine $engine): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        $due = ['done' => 0, 'failed' => 0, 'skipped' => 0];

        HiringAutomationRun::query()
            ->whereNull('ran_at')
            ->where('due_at', '<=', now())
            ->orderBy('id')
            ->chunkById($chunk, function ($runs) use ($engine, &$due) {
                foreach ($runs as $run) {
                    $due[$engine->runDue($run)]++;
                }
            });

        $idle = 0;

        HiringAutomation::query()
            ->where('trigger', AutomationTrigger::Idle->value)
            ->where('is_active', true)
            ->whereNotNull('idle_hours')
            ->orderBy('id')
            ->get()
            ->each(function (HiringAutomation $automation) use ($engine, $chunk, &$idle) {
                Applicant::query()
                    ->where('hiring_workflow_stage_id', $automation->hiring_workflow_stage_id)
                    ->where('status', ApplicantStatus::Active->value)
                    ->where('stage_entered_at', '<=', now()->subHours($automation->idle_hours))
                    ->whereNotExists(function ($query) use ($automation) {
                        $query->select(DB::raw(1))
                            ->from('hiring_automation_runs')
                            ->where('hiring_automation_runs.hiring_automation_id', $automation->id)
                            ->whereColumn('hiring_automation_runs.applicant_id', 'applicants.id')
                            ->whereColumn('hiring_automation_runs.stage_entered_at', 'applicants.stage_entered_at');
                    })
                    ->orderBy('id')
                    ->chunkById($chunk, function ($applicants) use ($engine, $automation, &$idle) {
                        foreach ($applicants as $applicant) {
                            if ($engine->runIdle($automation, $applicant)) {
                                $idle++;
                            }
                        }
                    });
            });

        $this->info("Delayed runs: {$due['done']} done, {$due['failed']} failed, {$due['skipped']} skipped.");
        $this->info("Idle automations run: {$idle}.");

        return self::SUCCESS;
    }
}
