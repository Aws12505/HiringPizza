<?php

namespace Tests\Feature\Hiring;

use App\Enums\StageType;
use App\Models\HiringAutomation;
use App\Models\HiringWorkflow;
use App\Models\HiringWorkflowStage;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class HiringAutomationApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private HiringWorkflow $workflow;

    private HiringWorkflowStage $screen;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->fakeAuthServer();

        $this->workflow = $this->makeWorkflow();
        $this->screen = $this->workflow->stages()->where('type', StageType::Review->value)->firstOrFail();
    }

    private function url(?HiringWorkflow $workflow = null, ?HiringWorkflowStage $stage = null): string
    {
        return '/api/v1/hiring-workflows/'.($workflow ?? $this->workflow)->id.'/stages/'.($stage ?? $this->screen)->id.'/automations';
    }

    private function sync(array $automations)
    {
        return $this->putJson($this->url(), ['automations' => $automations], $this->headers());
    }

    private function email(): MessageTemplate
    {
        return MessageTemplate::query()->create(['name' => 'Hello', 'subject' => 's', 'body' => 'b']);
    }

    public function test_creates_updates_and_deletes_by_id(): void
    {
        $template = $this->email();
        $interview = $this->workflow->stages()->where('type', StageType::Interview->value)->firstOrFail();

        $response = $this->sync([
            [
                'name' => 'Invite',
                'trigger' => 'entered_stage',
                'conditions' => ['match' => 'any', 'rules' => [['field' => 'answers.availability', 'op' => 'in', 'value' => ['weekends', 'open']]]],
                'actions' => [
                    ['type' => 'send_email', 'message_template_id' => $template->id, 'junk' => 'dropped'],
                    ['type' => 'move_to_stage', 'stage_id' => $interview->id],
                ],
                'delay_minutes' => 15,
            ],
            [
                'trigger' => 'idle',
                'idle_hours' => 48,
                'actions' => [['type' => 'notify_roles', 'roles' => ['Hiring Manager'], 'title' => '{{full_name}} is waiting']],
                'is_active' => false,
                'delay_minutes' => 99,
            ],
        ]);

        $response->assertOk()->assertJsonPath('data.id', $this->screen->id)->assertJsonCount(2, 'data.automations');
        $this->assertSame(['Invite', null], collect($response->json('data.automations'))->pluck('name')->all());

        [$first, $second] = $this->screen->automations()->get()->all();
        $this->assertSame(['type' => 'send_email', 'message_template_id' => $template->id], $first->actions[0]);
        $this->assertSame(15, $first->delay_minutes);
        $this->assertNull($first->idle_hours);
        $this->assertSame('any', $first->conditions['match']);
        $this->assertSame(0, $first->position);
        // Idle ignores any delay; is_active is kept.
        $this->assertSame(0, $second->delay_minutes);
        $this->assertSame(48, $second->idle_hours);
        $this->assertFalse($second->is_active);
        $this->assertSame(['Hiring Manager'], $second->actions[0]['roles']);
        $this->assertSame(1, $second->position);

        // Keep the first by id (changed), drop the second, add a new one.
        $this->sync([
            ['id' => $first->id, 'name' => 'Renamed', 'trigger' => 'answers_submitted', 'actions' => [['type' => 'reject', 'reason' => 'No']]],
            ['trigger' => 'entered_stage', 'actions' => [['type' => 'reject']]],
        ])->assertOk();

        $all = $this->screen->automations()->get();
        $this->assertCount(2, $all);
        $this->assertSame($first->id, $all[0]->id);
        $this->assertSame('Renamed', $all[0]->name);
        $this->assertNull($all[0]->conditions);
        $this->assertSame(0, $all[0]->delay_minutes);
        $this->assertSame(['type' => 'reject', 'reason' => 'No'], $all[0]->actions[0]);
        $this->assertSame('Rejected by automation', $all[1]->actions[0]['reason']);
        $this->assertNull(HiringAutomation::query()->find($second->id));

        // An empty list clears the stage.
        $this->sync([])->assertOk()->assertJsonCount(0, 'data.automations');
        $this->assertSame(0, $this->screen->automations()->count());
    }

    public function test_the_stage_must_belong_to_the_workflow(): void
    {
        $other = $this->makeWorkflow();

        $this->putJson($this->url($other), ['automations' => []], $this->headers())->assertNotFound();
        $this->putJson('/api/v1/hiring-workflows/9999/stages/'.$this->screen->id.'/automations', ['automations' => []], $this->headers())->assertNotFound();
    }

    public function test_validates_the_shape_of_every_part(): void
    {
        $otherStage = $this->makeWorkflow()->stages()->firstOrFail();
        $template = $this->email();
        $someoneElsesAutomation = HiringAutomation::query()->create([
            'hiring_workflow_stage_id' => $otherStage->id,
            'trigger' => 'idle',
            'idle_hours' => 5,
            'actions' => [['type' => 'reject']],
            'delay_minutes' => 0,
            'is_active' => true,
            'position' => 0,
        ]);

        $cases = [
            'no automations key' => [null, 'automations'],
            'unknown trigger' => [[['trigger' => 'nope', 'actions' => [['type' => 'reject']]]], 'automations.0.trigger'],
            'no actions' => [[['trigger' => 'entered_stage', 'actions' => []]], 'automations.0.actions'],
            'unknown action type' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'explode']]]], 'automations.0.actions.0.type'],
            'idle without hours' => [[['trigger' => 'idle', 'actions' => [['type' => 'reject']]]], 'automations.0.idle_hours'],
            'idle hours too big' => [[['trigger' => 'idle', 'idle_hours' => 2161, 'actions' => [['type' => 'reject']]]], 'automations.0.idle_hours'],
            'delay too long' => [[['trigger' => 'entered_stage', 'delay_minutes' => 43201, 'actions' => [['type' => 'reject']]]], 'automations.0.delay_minutes'],
            'negative delay' => [[['trigger' => 'entered_stage', 'delay_minutes' => -1, 'actions' => [['type' => 'reject']]]], 'automations.0.delay_minutes'],
            'id of another stage' => [[['id' => $someoneElsesAutomation->id, 'trigger' => 'entered_stage', 'actions' => [['type' => 'reject']]]], 'automations.0.id'],
            'bad condition field' => [[['trigger' => 'entered_stage', 'conditions' => ['rules' => [['field' => 'first_name', 'op' => 'equals', 'value' => 'x']]], 'actions' => [['type' => 'reject']]]], 'automations.0.conditions.rules.0.field'],
            'bad condition op' => [[['trigger' => 'entered_stage', 'conditions' => ['rules' => [['field' => 'email', 'op' => 'like', 'value' => 'x']]], 'actions' => [['type' => 'reject']]]], 'automations.0.conditions.rules.0.op'],
            'condition without value' => [[['trigger' => 'entered_stage', 'conditions' => ['rules' => [['field' => 'email', 'op' => 'equals']]], 'actions' => [['type' => 'reject']]]], 'automations.0.conditions.rules.0.value'],
            'in without a list' => [[['trigger' => 'entered_stage', 'conditions' => ['rules' => [['field' => 'email', 'op' => 'in', 'value' => 'x']]], 'actions' => [['type' => 'reject']]]], 'automations.0.conditions.rules.0.value'],
            'gt without a number' => [[['trigger' => 'entered_stage', 'conditions' => ['rules' => [['field' => 'days_in_stage', 'op' => 'gt', 'value' => 'many']]], 'actions' => [['type' => 'reject']]]], 'automations.0.conditions.rules.0.value'],
            'move to a stage of another workflow' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'move_to_stage', 'stage_id' => $otherStage->id]]]], 'automations.0.actions.0.stage_id'],
            'move without a stage' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'move_to_stage']]]], 'automations.0.actions.0.stage_id'],
            'unknown template' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'send_email', 'message_template_id' => $template->id + 50]]]], 'automations.0.actions.0.message_template_id'],
            'no roles' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'notify_roles', 'roles' => []]]]], 'automations.0.actions.0.roles'],
            'blank role' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'notify_roles', 'roles' => ['  ']]]]], 'automations.0.actions.0.roles'],
            'unknown owner' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'assign_owner', 'user_id' => 12345]]]], 'automations.0.actions.0.user_id'],
            'unknown document template' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'send_documents', 'document_template_ids' => [777]]]]], 'automations.0.actions.0.document_template_ids'],
            'no document templates' => [[['trigger' => 'entered_stage', 'actions' => [['type' => 'send_documents', 'document_template_ids' => []]]]], 'automations.0.actions.0.document_template_ids'],
        ];

        foreach ($cases as $label => [$automations, $errorKey]) {
            $payload = $automations === null ? [] : ['automations' => $automations];

            $this->putJson($this->url(), $payload, $this->headers())
                ->assertUnprocessable($label)
                ->assertJsonValidationErrors([$errorKey]);
        }

        $this->assertSame(0, $this->screen->automations()->count());
    }

    public function test_accepts_valid_parameters_for_every_action_type(): void
    {
        $template = $this->email();
        $user = User::query()->create(['id' => 51, 'name' => 'Pat', 'email' => 'pat@example.com']);
        $documentTemplateId = DB::table('document_templates')->insertGetId([
            'name' => 'W-4', 'body' => '<p>x</p>', 'fields' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $interview = $this->workflow->stages()->where('type', StageType::Interview->value)->firstOrFail();

        $this->sync([[
            'trigger' => 'interview_attended',
            'actions' => [
                ['type' => 'move_to_stage', 'stage_id' => $interview->id],
                ['type' => 'send_email', 'message_template_id' => $template->id],
                ['type' => 'notify_roles', 'roles' => ['Hiring Manager', 'Store Manager'], 'title' => 'T', 'body' => 'B'],
                ['type' => 'assign_owner', 'user_id' => $user->id],
                ['type' => 'send_documents', 'document_template_ids' => [$documentTemplateId]],
                ['type' => 'reject', 'reason' => 'Nope'],
            ],
        ]])->assertOk();

        $this->assertCount(6, $this->screen->automations()->sole()->actions);
    }
}
