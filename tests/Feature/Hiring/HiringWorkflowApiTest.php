<?php

namespace Tests\Feature\Hiring;

use App\Models\DocumentTemplate;
use App\Models\HiringAutomation;
use App\Models\HiringWorkflow;
use App\Models\MessageTemplate;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class HiringWorkflowApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false]);
        $this->fakeAuthServer();
    }

    private function question(string $key = 'age_18', array $overrides = []): array
    {
        return array_merge(['key' => $key, 'label' => 'Are you 18 or older?', 'type' => 'yes_no', 'required' => true], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(?array $stages = null, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Drivers',
            'description' => 'Delivery drivers',
            'stages' => $stages ?? [
                ['name' => 'Applied', 'type' => 'collect', 'settings' => ['questions' => [$this->question()]]],
                ['name' => 'Interview', 'type' => 'interview', 'settings' => ['location' => 'In store', 'min_notice_hours' => 4]],
                ['name' => 'Hired', 'type' => 'hired'],
                ['name' => 'Rejected', 'type' => 'rejected'],
            ],
        ], $overrides);
    }

    public function test_catalog_returns_workflows_templates_and_positions(): void
    {
        $workflow = $this->makeWorkflow();
        $stage = $workflow->stages()->orderBy('position')->first();
        $opening = $this->makeOpening($this->makeStore(), $workflow);
        $this->makeApplicant($opening);

        $message = MessageTemplate::query()->create(['name' => 'Welcome', 'subject' => 'Hi', 'body' => '<p>Hello {{first_name}}</p>']);
        $document = DocumentTemplate::query()->create(['name' => 'W-4', 'body' => '<p>[[field:sig]]</p>', 'fields' => [['key' => 'sig', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null]]]);
        Position::query()->create(['label' => 'Driver']);
        Position::query()->create(['label' => 'Cook']);

        $response = $this->getJson('/api/v1/hiring-setup', $this->headers())->assertOk();

        $data = $response->json('data');
        $this->assertSame(['workflows', 'message_templates', 'document_templates', 'positions', 'users'], array_keys($data));

        $this->assertCount(1, $data['workflows']);
        $row = $data['workflows'][0];
        $this->assertSame('Hourly crew', $row['name']);
        $this->assertSame(1, $row['openings_count']);
        $this->assertSame(['collect', 'review', 'interview', 'documents', 'hired', 'rejected'], array_column($row['stages'], 'type'));
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($row['stages'], 'position'));
        $this->assertSame(1, $row['stages'][0]['applicants_count']);
        $this->assertSame('age_18', $row['stages'][0]['settings']['questions'][0]['key']);
        $this->assertCount(1, $row['stages'][0]['automations']);
        $this->assertSame('answers_submitted', $row['stages'][0]['automations'][0]['trigger']);
        $this->assertSame([], $row['stages'][1]['automations']);

        $this->assertSame([['id' => $message->id, 'name' => 'Welcome', 'subject' => 'Hi', 'body' => '<p>Hello {{first_name}}</p>']], $data['message_templates']);
        $this->assertSame('W-4', $data['document_templates'][0]['name']);
        $this->assertSame('sig', $data['document_templates'][0]['fields'][0]['key']);
        $this->assertSame(['id', 'name', 'body', 'fields'], array_keys($data['document_templates'][0]));
        $this->assertSame('<p>[[field:sig]]</p>', $data['document_templates'][0]['body']);
        $this->assertSame(['Cook', 'Driver'], array_column($data['positions'], 'label'));
        $this->assertSame(['id', 'label'], array_keys($data['positions'][0]));
        $this->assertNotNull($stage);
        $this->assertNotNull($document);
    }

    public function test_store_creates_a_workflow_with_ordered_stages(): void
    {
        $template = DocumentTemplate::query()->create(['name' => 'W-4', 'body' => '<p>x</p>', 'fields' => []]);

        $stages = $this->body()['stages'];
        array_splice($stages, 2, 0, [['name' => 'Paperwork', 'type' => 'documents', 'settings' => ['document_template_ids' => [$template->id]]]]);

        $response = $this->postJson('/api/v1/hiring-workflows', $this->body($stages), $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Drivers')
            ->assertJsonPath('data.is_active', true);

        $workflow = HiringWorkflow::query()->sole();
        $created = $workflow->stages;

        $this->assertSame(['Applied', 'Interview', 'Paperwork', 'Hired', 'Rejected'], $created->pluck('name')->all());
        $this->assertSame([1, 2, 3, 4, 5], $created->pluck('position')->all());
        $this->assertSame(['collect', 'interview', 'documents', 'hired', 'rejected'], $created->pluck('type')->map->value->all());
        $this->assertSame(['collect', 'interview', 'documents', 'hired', 'rejected'], array_column($response->json('data.stages'), 'type'));

        // Settings are normalised to the documented shapes.
        $this->assertSame([[
            'key' => 'age_18', 'label' => 'Are you 18 or older?', 'type' => 'yes_no', 'required' => true, 'options' => [], 'help' => null,
        ]], $created[0]->settings['questions']);
        $this->assertSame(['location' => 'In store', 'min_notice_hours' => 4], $created[1]->settings);
        $this->assertSame(['document_template_ids' => [$template->id]], $created[2]->settings);
        $this->assertSame([], $created[3]->settings);
    }

    public function test_store_validation(): void
    {
        $post = fn (array $body) => $this->postJson('/api/v1/hiring-workflows', $body, $this->headers());
        $collect = ['name' => 'Applied', 'type' => 'collect'];
        $hired = ['name' => 'Hired', 'type' => 'hired'];
        $rejected = ['name' => 'Rejected', 'type' => 'rejected'];

        $post([])->assertUnprocessable()->assertJsonValidationErrors(['name', 'stages']);

        // At least 3 stages.
        $post($this->body([$collect, $hired]))->assertUnprocessable()->assertJsonValidationErrors(['stages']);

        // The first stage is collect.
        $post($this->body([['name' => 'Screen', 'type' => 'review'], $collect, $hired, $rejected]))
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.type']);

        // Exactly one hired and one rejected.
        $post($this->body([$collect, $hired, ['name' => 'Hired 2', 'type' => 'hired'], $rejected]))
            ->assertUnprocessable()->assertJsonValidationErrors(['stages']);
        $post($this->body([$collect, $hired, ['name' => 'Screen', 'type' => 'review']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['stages']);

        $post($this->body([['name' => 'Applied', 'type' => 'nope'], $hired, $rejected]))
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.type']);

        // Stage ids make no sense on create.
        $post($this->body([['id' => 5] + $collect, $hired, $rejected]))
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.id']);

        $this->assertSame(0, HiringWorkflow::query()->count());
    }

    public function test_store_validates_collect_questions(): void
    {
        $post = fn (array $questions) => $this->postJson('/api/v1/hiring-workflows', $this->body([
            ['name' => 'Applied', 'type' => 'collect', 'settings' => ['questions' => $questions]],
            ['name' => 'Hired', 'type' => 'hired'],
            ['name' => 'Rejected', 'type' => 'rejected'],
        ]), $this->headers());

        $post([$this->question('age_18'), $this->question('age_18')])
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.1.key']);

        foreach (['Age 18', '18_age', 'age-18', ''] as $bad) {
            $post([$this->question($bad)])->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.0.key']);
        }

        $post([$this->question('pick', ['type' => 'select'])])
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.0.options']);
        $post([$this->question('pick', ['type' => 'multiselect', 'options' => []])])
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.0.options']);

        $post([$this->question('x', ['type' => 'rating'])])
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.0.type']);
        $post([['key' => 'x', 'type' => 'text']])
            ->assertUnprocessable()->assertJsonValidationErrors(['stages.0.settings.questions.0.label']);

        $post([$this->question('pick', ['type' => 'select', 'options' => ['a', 'b']]), $this->question('age_18')])->assertCreated();
        $this->assertSame(['a', 'b'], HiringWorkflow::query()->sole()->stages->first()->settings['questions'][0]['options']);
    }

    public function test_question_keys_are_unique_across_collect_stages(): void
    {
        $this->postJson('/api/v1/hiring-workflows', $this->body([
            ['name' => 'Applied', 'type' => 'collect', 'settings' => ['questions' => [$this->question('same')]]],
            ['name' => 'More info', 'type' => 'collect', 'settings' => ['questions' => [$this->question('same')]]],
            ['name' => 'Hired', 'type' => 'hired'],
            ['name' => 'Rejected', 'type' => 'rejected'],
        ]), $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['stages.1.settings.questions.0.key']);
    }

    public function test_store_validates_document_template_ids(): void
    {
        $this->postJson('/api/v1/hiring-workflows', $this->body([
            ['name' => 'Applied', 'type' => 'collect'],
            ['name' => 'Paperwork', 'type' => 'documents', 'settings' => ['document_template_ids' => [999]]],
            ['name' => 'Hired', 'type' => 'hired'],
            ['name' => 'Rejected', 'type' => 'rejected'],
        ]), $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['stages.1.settings.document_template_ids.0']);
    }

    public function test_update_keeps_creates_and_deletes_stages(): void
    {
        $workflow = $this->makeWorkflow();
        $stages = $workflow->stages->keyBy(fn ($stage) => $stage->type->value);
        $applied = $stages['collect'];
        $screen = $stages['review'];
        $interview = $stages['interview'];
        $paperwork = $stages['documents'];
        $hired = $stages['hired'];
        $rejected = $stages['rejected'];

        // An automation on a stage that survives and on one that goes away.
        HiringAutomation::query()->create(['hiring_workflow_stage_id' => $paperwork->id, 'trigger' => 'entered_stage', 'actions' => [], 'name' => 'Doomed']);
        $keptAutomations = $applied->automations()->count();

        $response = $this->putJson('/api/v1/hiring-workflows/'.$workflow->id, [
            'name' => 'Hourly crew v2',
            'description' => null,
            'is_active' => false,
            'stages' => [
                ['id' => $applied->id, 'name' => 'Applied (renamed)', 'type' => 'collect', 'settings' => ['questions' => [$this->question('can_drive')]]],
                // New stage in the middle; Screen and Paperwork (no applicants) are dropped.
                ['name' => 'Phone call', 'type' => 'review'],
                ['id' => $interview->id, 'name' => 'Interview', 'type' => 'interview', 'settings' => ['location' => 'On site', 'min_notice_hours' => 1]],
                ['id' => $rejected->id, 'name' => 'Rejected', 'type' => 'rejected'],
                ['id' => $hired->id, 'name' => 'Hired', 'type' => 'hired'],
            ],
        ], $this->headers());

        $response->assertOk()->assertJsonPath('data.name', 'Hourly crew v2')->assertJsonPath('data.is_active', false);

        $fresh = $workflow->fresh()->stages;
        $this->assertSame(['Applied (renamed)', 'Phone call', 'Interview', 'Rejected', 'Hired'], $fresh->pluck('name')->all());
        $this->assertSame([1, 2, 3, 4, 5], $fresh->pluck('position')->all());

        // Kept by id, created for new, deleted for missing.
        $this->assertSame([$applied->id, $interview->id, $rejected->id, $hired->id], $fresh->whereIn('id', [$applied->id, $interview->id, $rejected->id, $hired->id])->sortBy('position')->pluck('id')->values()->all());
        $this->assertNotContains($screen->id, $fresh->pluck('id')->all());
        $this->assertNotContains($paperwork->id, $fresh->pluck('id')->all());
        $this->assertDatabaseMissing('hiring_workflow_stages', ['id' => $screen->id]);
        $this->assertSame('Phone call', $fresh[1]->name);
        $this->assertNotContains($fresh[1]->id, [$applied->id, $screen->id, $interview->id, $paperwork->id, $hired->id, $rejected->id]);
        $this->assertSame('can_drive', $fresh[0]->settings['questions'][0]['key']);
        $this->assertSame('On site', $fresh[2]->settings['location']);

        // Automations of kept stages stay; the deleted stage's go with it.
        $this->assertSame($keptAutomations, $applied->fresh()->automations()->count());
        $this->assertDatabaseMissing('hiring_automations', ['name' => 'Doomed']);

        $this->assertSame(1, HiringWorkflow::query()->count());
    }

    public function test_update_refuses_to_delete_a_stage_with_applicants(): void
    {
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($this->makeStore(), $workflow);
        $screen = $workflow->stages()->where('type', 'review')->firstOrFail();
        $this->makeApplicant($opening, ['hiring_workflow_stage_id' => $screen->id]);

        $keep = $workflow->stages->reject(fn ($stage) => $stage->id === $screen->id)
            ->map(fn ($stage) => ['id' => $stage->id, 'name' => $stage->name.' changed', 'type' => $stage->type->value, 'settings' => $stage->settings])
            ->values()->all();

        $response = $this->putJson('/api/v1/hiring-workflows/'.$workflow->id, ['name' => 'Changed', 'stages' => $keep], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stages']);

        $this->assertStringContainsString('"Screen"', $response->json('errors.stages.0'));

        // Nothing was written: not the name, not the renamed stages.
        $this->assertSame('Hourly crew', $workflow->fresh()->name);
        $this->assertSame(6, $workflow->stages()->count());
        $this->assertDatabaseHas('hiring_workflow_stages', ['id' => $screen->id, 'name' => 'Screen']);
        $this->assertSame('Applied', $workflow->stages()->first()->name);

        // Keeping it works.
        $all = $workflow->stages->map(fn ($stage) => ['id' => $stage->id, 'name' => $stage->name, 'type' => $stage->type->value, 'settings' => $stage->settings])->all();
        $this->putJson('/api/v1/hiring-workflows/'.$workflow->id, ['name' => 'Changed', 'stages' => $all], $this->headers())->assertOk();
        $this->assertSame('Changed', $workflow->fresh()->name);
    }

    public function test_update_refuses_to_turn_a_stage_with_applicants_into_or_out_of_hired(): void
    {
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($this->makeStore(), $workflow);
        $hired = $workflow->stages()->where('type', 'hired')->firstOrFail();
        $this->makeApplicant($opening, ['hiring_workflow_stage_id' => $hired->id, 'status' => 'hired']);

        $stages = $workflow->stages->map(fn ($stage) => [
            'id' => $stage->id,
            'name' => $stage->name,
            'type' => $stage->id === $hired->id ? 'review' : $stage->type->value,
            'settings' => $stage->settings,
        ])->all();
        // Keeps the "exactly one hired" rule satisfied so only the finality guard can refuse.
        $stages[] = ['name' => 'New hired', 'type' => 'hired'];

        $this->putJson('/api/v1/hiring-workflows/'.$workflow->id, ['name' => 'x', 'stages' => $stages], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stages']);
        $this->assertSame('hired', $hired->fresh()->type->value);
    }

    public function test_update_rejects_stage_ids_of_another_workflow_and_applies_the_same_rules(): void
    {
        $workflow = $this->makeWorkflow();
        $other = $this->makeWorkflow();
        $foreign = $other->stages()->first();
        $url = '/api/v1/hiring-workflows/'.$workflow->id;

        $this->putJson($url, $this->body([
            ['id' => $foreign->id, 'name' => 'Applied', 'type' => 'collect'],
            ['name' => 'Hired', 'type' => 'hired'],
            ['name' => 'Rejected', 'type' => 'rejected'],
        ]), $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['stages.0.id']);

        $this->putJson($url, $this->body([['name' => 'Applied', 'type' => 'collect']]), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['stages']);

        $this->putJson($url, ['stages' => []], $this->headers())->assertUnprocessable();
        $this->assertSame(6, $workflow->stages()->count());
    }

    public function test_destroy_deletes_an_unused_workflow_and_refuses_a_used_one(): void
    {
        $unused = $this->makeWorkflow();
        $used = $this->makeWorkflow();
        $this->makeOpening($this->makeStore(), $used);

        $this->deleteJson('/api/v1/hiring-workflows/'.$used->id, [], $this->headers())
            ->assertStatus(409)->assertJsonStructure(['message']);
        $this->assertDatabaseHas('hiring_workflows', ['id' => $used->id]);
        $this->assertSame(6, $used->stages()->count());

        $this->deleteJson('/api/v1/hiring-workflows/'.$unused->id, [], $this->headers())->assertNoContent();
        $this->assertDatabaseMissing('hiring_workflows', ['id' => $unused->id]);
        $this->assertDatabaseMissing('hiring_workflow_stages', ['hiring_workflow_id' => $unused->id]);

        $this->deleteJson('/api/v1/hiring-workflows/'.$unused->id, [], $this->headers())->assertNotFound();
    }
}
