<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\HiringAutomation;
use App\Models\HiringAutomationRun;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Models\MessageTemplate;
use App\Services\Hiring\ApplicantPipelineService;
use App\Services\Hiring\AutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class RunHiringAutomationsCommandTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private HiringWorkflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);

        $this->workflow = $this->makeWorkflow();
    }

    private function stage(StageType $type): HiringWorkflowStage
    {
        return $this->workflow->stages()->where('type', $type->value)->firstOrFail();
    }

    private function applicant(HiringWorkflowStage $stage, array $attributes = []): Applicant
    {
        return $this->makeApplicant(
            $this->makeOpening($this->makeStore(), $this->workflow),
            array_merge(['hiring_workflow_stage_id' => $stage->id], $attributes),
        );
    }

    private function automation(HiringWorkflowStage $stage, string $trigger, array $actions, array $attributes = []): HiringAutomation
    {
        return HiringAutomation::query()->create(array_merge([
            'hiring_workflow_stage_id' => $stage->id,
            'name' => 'Test automation',
            'trigger' => $trigger,
            'actions' => $actions,
            'delay_minutes' => 0,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    private function emailCount(): int
    {
        return HiringOutboxEvent::query()->where('subject', 'notifications.v1.email.send')->count();
    }

    private function notifyAction(): array
    {
        return ['type' => 'notify_roles', 'roles' => ['Hiring Manager'], 'title' => '{{full_name}} is waiting', 'body' => ''];
    }

    private function runCommand(): string
    {
        Artisan::call('hiring:run-automations');

        return Artisan::output();
    }

    public function test_a_delayed_run_fires_once_it_is_due(): void
    {
        $template = MessageTemplate::query()->create(['name' => 'Hello', 'subject' => 'Hi {{first_name}}', 'body' => '<p>Hi</p>']);
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]], ['delay_minutes' => 60]);

        $applicant = $this->applicant($this->stage(StageType::Collect));
        app(AutomationEngine::class)->fire($applicant, 'entered_stage');

        $this->assertSame(1, HiringAutomationRun::query()->whereNull('ran_at')->count());

        // Not due yet.
        $this->runCommand();
        $this->assertSame(0, $this->emailCount());

        $this->travel(61)->minutes();
        $output = $this->runCommand();

        $this->assertSame(1, $this->emailCount());
        $run = HiringAutomationRun::query()->sole();
        $this->assertNotNull($run->ran_at);
        $this->assertSame('done', $run->result);
        $this->assertSame(1, $applicant->events()->where('type', 'automation_ran')->count());
        $this->assertStringContainsString('1 done', $output);

        // Running again does not send it twice.
        $this->runCommand();
        $this->assertSame(1, $this->emailCount());
    }

    public function test_a_delayed_run_is_skipped_when_the_applicant_moved_or_left(): void
    {
        $collect = $this->stage(StageType::Collect);
        $template = MessageTemplate::query()->create(['name' => 'Hello', 'subject' => 'Hi', 'body' => '<p>Hi</p>']);
        $this->automation($collect, 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]], ['delay_minutes' => 10]);

        $moved = $this->applicant($collect);
        $withdrawn = $this->applicant($collect);
        $engine = app(AutomationEngine::class);
        $engine->fire($moved, 'entered_stage');
        $engine->fire($withdrawn, 'entered_stage');
        $this->assertSame(2, HiringAutomationRun::query()->count());

        $this->travel(5)->seconds();
        app(ApplicantPipelineService::class)->moveTo($moved, $this->stage(StageType::Review), 'user', 9);
        $withdrawn->forceFill(['status' => ApplicantStatus::Withdrawn])->save();

        $this->travel(11)->minutes();
        $output = $this->runCommand();

        $this->assertSame(0, $this->emailCount());
        $this->assertSame(2, HiringAutomationRun::query()->where('result', 'skipped')->count());
        $this->assertStringContainsString('2 skipped', $output);
    }

    public function test_an_idle_automation_runs_once_per_stage_entry(): void
    {
        $screen = $this->stage(StageType::Review);
        $this->automation($screen, 'idle', [$this->notifyAction()], ['idle_hours' => 72]);

        $waiting = $this->applicant($screen, ['stage_entered_at' => now()->subHours(73)]);
        $fresh = $this->applicant($screen, ['stage_entered_at' => now()->subHours(10)]);
        $elsewhere = $this->applicant($this->stage(StageType::Collect), ['stage_entered_at' => now()->subDays(10)]);
        $withdrawn = $this->applicant($screen, ['stage_entered_at' => now()->subDays(10), 'status' => ApplicantStatus::Withdrawn]);

        $output = $this->runCommand();

        $notifications = HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->get();
        $this->assertCount(1, $notifications);
        $this->assertSame('Ava Rivera is waiting', $notifications->sole()->payload['data']['payload']['title']);
        $this->assertSame("/operations/recruiting?applicant={$waiting->id}", $notifications->sole()->payload['data']['payload']['action_url']);
        $this->assertSame(1, HiringAutomationRun::query()->where('applicant_id', $waiting->id)->where('result', 'done')->count());
        $this->assertSame(0, HiringAutomationRun::query()->whereIn('applicant_id', [$fresh->id, $elsewhere->id, $withdrawn->id])->count());
        $this->assertStringContainsString('Idle automations run: 1', $output);

        // Again: nothing new for the same stage entry.
        $this->runCommand();
        $this->assertSame(1, HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->count());

        // The fresh applicant gets there too, later.
        $this->travel(3)->days();
        $this->runCommand();
        $this->assertSame(2, HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->count());
        $this->assertSame(1, HiringAutomationRun::query()->where('applicant_id', $fresh->id)->count());

        // Leaving and re-entering the stage is a new stage entry.
        app(ApplicantPipelineService::class)->moveTo($waiting->fresh(), $this->stage(StageType::Interview), 'user', 9);
        app(ApplicantPipelineService::class)->moveTo($waiting->fresh(), $screen, 'user', 9);
        $this->travel(4)->days();
        $this->runCommand();
        $this->assertSame(3, HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->count());
    }

    public function test_an_idle_automation_respects_its_conditions_including_days_in_stage(): void
    {
        $screen = $this->stage(StageType::Review);
        $this->automation($screen, 'idle', [$this->notifyAction()], [
            'idle_hours' => 24,
            'conditions' => ['match' => 'all', 'rules' => [['field' => 'days_in_stage', 'op' => 'gte', 'value' => 3]]],
        ]);

        $this->applicant($screen, ['stage_entered_at' => now()->subDays(2)]);
        $this->runCommand();
        $this->assertSame(0, HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->count());

        $this->travel(2)->days();
        $this->runCommand();
        $this->assertSame(1, HiringOutboxEvent::query()->where('subject', 'notifications.v1.notification.role.send')->count());
    }

    public function test_inactive_idle_automations_do_not_run(): void
    {
        $screen = $this->stage(StageType::Review);
        $this->automation($screen, 'idle', [$this->notifyAction()], ['idle_hours' => 1, 'is_active' => false]);
        $this->applicant($screen, ['stage_entered_at' => now()->subDays(5)]);

        $this->runCommand();

        $this->assertSame(0, HiringAutomationRun::query()->count());
    }
}
