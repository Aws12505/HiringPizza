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
use App\Models\User;
use App\Services\Hiring\ApplicantDocumentService;
use App\Services\Hiring\ApplicantMailer;
use App\Services\Hiring\AutomationEngine;
use Database\Seeders\HiringWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class AutomationEngineTest extends TestCase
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

    private function applicant(array $attributes = []): Applicant
    {
        return $this->makeApplicant($this->makeOpening($this->makeStore(), $this->workflow, ['title' => 'Driver']), $attributes);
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

    private function template(string $name = 'Hello', string $subject = 'Hi {{first_name}}', string $body = '<p>Hello {{full_name}} about {{opening}}</p>'): MessageTemplate
    {
        return MessageTemplate::query()->create(['name' => $name, 'subject' => $subject, 'body' => $body]);
    }

    private function outbox(string $subject): Collection
    {
        return HiringOutboxEvent::query()->where('subject', $subject)->orderBy('id')->get();
    }

    private function fire(Applicant $applicant, string $trigger): void
    {
        app(AutomationEngine::class)->fire($applicant, $trigger);
    }

    public function test_fire_sends_the_email_with_merge_fields_filled_and_html_escaped(): void
    {
        $template = $this->template('Welcome', 'Thanks {{first_name}}', '<p>Hi {{first_name}} {{last_name}}, {{opening}} at {{store}}</p><p><a href="{{portal_link}}">link</a></p>');
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]]);
        $applicant = $this->applicant(['first_name' => '<b>Ava</b>', 'last_name' => "O'Neil & Co"]);

        $this->fire($applicant, 'entered_stage');

        $email = $this->outbox('notifications.v1.email.send')->sole();
        $data = $email->payload['data'];
        $this->assertSame('applicant_message', $data['template']);
        // The subject is plain text, the body is HTML.
        $this->assertSame('Thanks <b>Ava</b>', $data['subject']);
        $this->assertSame([], $data['attachments']);
        $this->assertSame($applicant->email, $data['users'][0]['email']);
        $user = $data['users'][0]['data'];
        $this->assertSame('Thanks <b>Ava</b>', $user['subject']);
        $this->assertStringContainsString('&lt;b&gt;Ava&lt;/b&gt;', $user['body_html']);
        $this->assertStringContainsString('O&#039;Neil &amp; Co', $user['body_html']);
        $this->assertStringNotContainsString('<b>Ava', $user['body_html']);
        $this->assertStringContainsString('Driver at 03759-00001', $user['body_html']);
        $this->assertStringContainsString('href="https://portal.test/applicant/'.$applicant->portal_token.'"', $user['body_html']);
        $this->assertSame('03759-00001', $user['store']);
        $this->assertSame('Driver', $user['opening']);

        $this->assertSame(['email_sent', 'automation_ran'], $applicant->events()->orderBy('id')->pluck('type')->all());
        $sent = $applicant->events()->where('type', 'email_sent')->sole();
        $this->assertSame('system', $sent->actor);
        $this->assertNull($sent->user_id);
        $this->assertSame($template->id, $sent->data['message_template_id']);

        $ran = $applicant->events()->where('type', 'automation_ran')->sole();
        $this->assertSame('system', $ran->actor);
        $this->assertSame('done', $ran->data['result']);
        $this->assertSame('entered_stage', $ran->data['trigger']);
        $this->assertSame('send_email', $ran->data['actions'][0]['type']);

        $run = HiringAutomationRun::query()->sole();
        $this->assertSame('done', $run->result);
        $this->assertNotNull($run->ran_at);
        $this->assertNull($run->error);
    }

    public function test_only_matching_trigger_conditions_and_active_automations_run(): void
    {
        $template = $this->template();
        $actions = [['type' => 'send_email', 'message_template_id' => $template->id]];
        $collect = $this->stage(StageType::Collect);

        $this->automation($collect, 'answers_submitted', $actions);
        $this->automation($collect, 'entered_stage', $actions, ['is_active' => false]);
        $this->automation($collect, 'entered_stage', $actions, ['conditions' => [
            'match' => 'all', 'rules' => [['field' => 'answers.age_18', 'op' => 'equals', 'value' => 'no']],
        ]]);
        // Another stage's automation never runs for an applicant that is not there.
        $this->automation($this->stage(StageType::Review), 'entered_stage', $actions);

        $applicant = $this->applicant(['answers' => ['age_18' => 'yes']]);
        $this->fire($applicant, 'entered_stage');

        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());
        $this->assertSame(0, HiringAutomationRun::query()->count());

        $applicant->forceFill(['answers' => ['age_18' => 'no']])->save();
        $this->fire($applicant, 'entered_stage');
        $this->assertSame(1, $this->outbox('notifications.v1.email.send')->count());
    }

    public function test_it_only_works_on_active_applicants_and_never_runs_idle(): void
    {
        $template = $this->template();
        $actions = [['type' => 'send_email', 'message_template_id' => $template->id]];
        $collect = $this->stage(StageType::Collect);
        $this->automation($collect, 'entered_stage', $actions);
        $this->automation($collect, 'idle', $actions, ['idle_hours' => 1]);

        $withdrawn = $this->applicant(['status' => ApplicantStatus::Withdrawn]);
        $this->fire($withdrawn, 'entered_stage');
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());

        $active = $this->applicant();
        $this->fire($active, 'idle');
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());
    }

    public function test_actions_run_in_order_and_a_move_chains_into_the_next_stages_automations(): void
    {
        $collect = $this->stage(StageType::Collect);
        $screen = $this->stage(StageType::Review);
        $template = $this->template();

        $this->automation($collect, 'entered_stage', [['type' => 'move_to_stage', 'stage_id' => $screen->id]], ['name' => 'Advance']);
        // Not run: the move ended this stage's automations.
        $this->automation($collect, 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]], ['position' => 1]);
        $this->automation($screen, 'entered_stage', [[
            'type' => 'notify_roles',
            'roles' => ['Hiring Manager'],
            'title' => '{{full_name}} reached Screen',
            'body' => 'For <{{opening}}>',
        ]]);

        $applicant = $this->applicant();
        $this->fire($applicant, 'entered_stage');

        $this->assertSame($screen->id, $applicant->fresh()->hiring_workflow_stage_id);
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());

        $notification = $this->outbox('notifications.v1.notification.role.send')->sole()->payload['data'];
        $this->assertSame(['web'], $notification['channels']);
        $this->assertSame(['Hiring Manager'], $notification['roles']);
        $this->assertSame(['03759-00001'], $notification['stores']);
        $this->assertSame('applicant_automation', $notification['payload']['type']);
        // Plain text: merge fields are not HTML-escaped here.
        $this->assertSame('Ava Rivera reached Screen', $notification['payload']['title']);
        $this->assertSame('For <Driver>', $notification['payload']['body']);
        $this->assertSame("/operations/recruiting?applicant={$applicant->id}", $notification['payload']['action_url']);

        $this->assertSame(1, $this->outbox('hiring.v1.applicant.stage_changed')->count());
        $this->assertSame(2, $applicant->events()->where('type', 'automation_ran')->count());
        $this->assertSame(2, HiringAutomationRun::query()->where('result', 'done')->count());
    }

    public function test_reject_action_rejects_and_the_following_email_still_goes_out(): void
    {
        (new HiringWorkflowSeeder)->addStandardAutomations($this->workflow);
        $applicant = $this->applicant(['answers' => ['age_18' => 'no']]);

        $this->fire($applicant, 'answers_submitted');

        $fresh = $applicant->fresh();
        $this->assertSame(ApplicantStatus::Rejected, $fresh->status);
        $this->assertSame('Must be 18 or older', $fresh->rejected_reason);
        $this->assertSame($this->stage(StageType::Rejected)->id, $fresh->hiring_workflow_stage_id);

        $email = $this->outbox('notifications.v1.email.send')->sole()->payload['data'];
        $this->assertSame('Your application for Driver', $email['subject']);

        // An adult applicant is left alone.
        $adult = $this->applicant(['answers' => ['age_18' => 'yes']]);
        $this->fire($adult, 'answers_submitted');
        $this->assertSame(ApplicantStatus::Active, $adult->fresh()->status);
    }

    public function test_the_seeder_adds_the_standard_templates_and_automations_once(): void
    {
        $seeder = new HiringWorkflowSeeder;
        $seeder->addStandardAutomations($this->workflow);
        $seeder->addStandardAutomations($this->workflow);

        $this->assertSame(
            ['Application received', 'Interview invite', 'Not moving forward', 'Paperwork ready'],
            MessageTemplate::query()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertStringContainsString('{{portal_link}}', MessageTemplate::query()->where('name', 'Interview invite')->value('body'));

        $names = fn (StageType $type) => $this->stage($type)->automations()->pluck('name')->all();
        $this->assertSame(['Reject under 18', 'Application received'], $names(StageType::Collect));
        $this->assertSame(['Waiting in Screen'], $names(StageType::Review));
        $this->assertSame(['Interview invite'], $names(StageType::Interview));
        $this->assertSame(['Paperwork ready'], $names(StageType::Documents));

        $idle = $this->stage(StageType::Review)->automations()->sole();
        $this->assertSame('idle', $idle->trigger->value);
        $this->assertSame(72, $idle->idle_hours);
        $this->assertSame(['Hiring Manager'], $idle->actions[0]['roles']);
        $this->assertSame('{{full_name}} waiting 3 days in Screen', $idle->actions[0]['title']);

        $reject = $this->stage(StageType::Collect)->automations()->where('name', 'Reject under 18')->sole();
        $this->assertSame(['reject', 'send_email'], array_column($reject->actions, 'type'));
    }

    public function test_assign_owner_and_missing_owner(): void
    {
        $user = User::query()->create(['id' => 41, 'name' => 'Pat Manager', 'email' => 'pat@example.com']);
        $collect = $this->stage(StageType::Collect);
        $this->automation($collect, 'entered_stage', [['type' => 'assign_owner', 'user_id' => $user->id]]);
        $this->automation($collect, 'answers_submitted', [['type' => 'assign_owner', 'user_id' => 9999]]);

        $applicant = $this->applicant();
        $this->fire($applicant, 'entered_stage');

        $this->assertSame(41, $applicant->fresh()->owner_user_id);
        $this->assertSame(1, $applicant->events()->where('type', 'owner_changed')->count());

        $this->fire($applicant, 'answers_submitted');
        $this->assertSame(41, $applicant->fresh()->owner_user_id);
        $this->assertSame('failed', HiringAutomationRun::query()->latest('id')->first()->result);
    }

    public function test_send_documents_calls_the_document_service(): void
    {
        $ids = collect(['A', 'B'])->map(fn (string $name) => DB::table('document_templates')->insertGetId([
            'name' => $name, 'body' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]))->all();

        $this->mock(ApplicantDocumentService::class)
            ->shouldReceive('send')
            ->once()
            ->withArgs(fn (Applicant $applicant, array $sent) => $sent === $ids)
            ->andReturn(new Collection);

        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_documents', 'document_template_ids' => $ids]]);

        $this->fire($this->applicant(), 'entered_stage');

        $this->assertSame('done', HiringAutomationRun::query()->sole()->result);
    }

    public function test_a_missing_template_is_recorded_as_failed_and_the_other_actions_still_run(): void
    {
        $gone = $this->template('Gone');
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [
            ['type' => 'send_email', 'message_template_id' => $gone->id],
            ['type' => 'notify_roles', 'roles' => ['Hiring Manager'], 'title' => 'Hello', 'body' => ''],
        ]);

        // Deleting the template empties the action's reference.
        $gone->delete();

        $applicant = $this->applicant();
        $this->fire($applicant, 'entered_stage');

        $run = HiringAutomationRun::query()->sole();
        $this->assertSame('failed', $run->result);
        $this->assertStringContainsString('send_email', $run->error);
        $this->assertStringContainsString('template', $run->error);
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());
        $this->assertSame(1, $this->outbox('notifications.v1.notification.role.send')->count());

        $ran = $applicant->events()->where('type', 'automation_ran')->sole();
        $this->assertSame('failed', $ran->data['result']);
        $this->assertSame('failed', $ran->data['actions'][0]['result']);
        $this->assertSame('done', $ran->data['actions'][1]['result']);
    }

    public function test_an_exception_is_recorded_and_never_thrown_to_the_caller(): void
    {
        $template = $this->template();
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]]);

        $this->mock(ApplicantMailer::class)->shouldReceive('send')->andThrow(new \RuntimeException('mail is down'));

        $this->fire($this->applicant(), 'entered_stage');

        $run = HiringAutomationRun::query()->sole();
        $this->assertSame('failed', $run->result);
        $this->assertStringContainsString('mail is down', $run->error);
    }

    public function test_a_due_run_that_throws_before_executing_is_marked_failed_and_reported(): void
    {
        Exceptions::fake();
        $template = $this->template();
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]], ['delay_minutes' => 30]);

        $applicant = $this->applicant();
        $this->fire($applicant, 'entered_stage');
        $run = HiringAutomationRun::query()->sole();

        // Something breaks after the run was taken but before its actions start.
        HiringAutomation::retrieved(fn () => throw new \RuntimeException('database went away'));

        $this->assertSame('failed', app(AutomationEngine::class)->runDue($run));

        $run->refresh();
        $this->assertNotNull($run->ran_at);
        $this->assertSame('failed', $run->result);
        $this->assertStringContainsString('database went away', $run->error);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'database went away');
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());
    }

    public function test_a_delayed_automation_queues_one_run_and_does_nothing_yet(): void
    {
        $template = $this->template();
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]], ['delay_minutes' => 30]);

        $applicant = $this->applicant();
        $this->fire($applicant, 'entered_stage');
        $this->fire($applicant, 'entered_stage');

        $run = HiringAutomationRun::query()->sole();
        $this->assertNull($run->ran_at);
        $this->assertNull($run->result);
        $this->assertSame($applicant->stage_entered_at->timestamp, $run->stage_entered_at->timestamp);
        $this->assertEqualsWithDelta(now()->addMinutes(30)->timestamp, $run->due_at->timestamp, 2);
        $this->assertSame(0, $this->outbox('notifications.v1.email.send')->count());
    }

    public function test_automations_that_send_applicants_back_and_forth_stop_at_the_loop_guard(): void
    {
        $screen = $this->stage(StageType::Review);
        $interview = $this->stage(StageType::Interview);

        $this->automation($screen, 'entered_stage', [['type' => 'move_to_stage', 'stage_id' => $interview->id]]);
        $this->automation($interview, 'entered_stage', [['type' => 'move_to_stage', 'stage_id' => $screen->id]]);

        $applicant = $this->applicant(['hiring_workflow_stage_id' => $screen->id]);
        $this->fire($applicant, 'entered_stage');

        $this->assertSame(
            1,
            $applicant->events()->where('type', 'automation_ran')->get()->filter(fn ($event) => $event->data['result'] === 'failed')->count(),
        );
        $guard = HiringAutomationRun::query()->where('result', 'failed')->sole();
        $this->assertStringContainsString('more than 10 times', $guard->error);
        $this->assertSame(AutomationEngine::MAX_DEPTH, $this->outbox('hiring.v1.applicant.stage_changed')->count());

        // The depth counter is back at zero: ordinary automations work again.
        $template = $this->template();
        $this->automation($this->stage(StageType::Collect), 'entered_stage', [['type' => 'send_email', 'message_template_id' => $template->id]]);
        $this->fire($this->applicant(), 'entered_stage');
        $this->assertSame(1, $this->outbox('notifications.v1.email.send')->count());
    }
}
