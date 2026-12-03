<?php

namespace Tests\Feature\Hiring;

use App\Enums\StageType;
use App\Models\HiringAutomation;
use App\Models\HiringWorkflowStage;
use App\Models\MessageTemplate;
use App\Services\Hiring\HiringWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

/**
 * Stage settings, automation conditions and automation actions live in child
 * tables; the model keeps them readable and writable as arrays.
 */
class SetupChildTablesTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private function stage(StageType $type): HiringWorkflowStage
    {
        return $this->makeWorkflow()->stages()->where('type', $type->value)->firstOrFail();
    }

    private function automation(HiringWorkflowStage $stage, array $attributes = []): HiringAutomation
    {
        return HiringAutomation::query()->create(array_merge([
            'hiring_workflow_stage_id' => $stage->id,
            'trigger' => 'entered_stage',
            'actions' => [['type' => 'reject', 'reason' => 'No']],
        ], $attributes));
    }

    public function test_collect_settings_are_stored_as_rows_and_read_back_in_the_same_shape(): void
    {
        $stage = $this->stage(StageType::Collect);

        $questions = [
            ['key' => 'plain', 'label' => 'Plain', 'type' => 'text', 'required' => false, 'options' => [], 'help' => 'Say it'],
            ['key' => 'pick', 'label' => 'Pick', 'type' => 'multiselect', 'required' => true, 'options' => ['b', 'a', 'c'], 'help' => null],
        ];

        $stage->update(['settings' => ['questions' => $questions]]);

        $fresh = HiringWorkflowStage::query()->findOrFail($stage->id);
        $this->assertSame(['questions' => $questions], $fresh->settings);
        $this->assertSame(['questions' => $questions], $stage->settings);
        $this->assertSame(2, DB::table('hiring_stage_questions')->where('hiring_workflow_stage_id', $stage->id)->count());
        $this->assertSame(['b', 'a', 'c'], DB::table('hiring_stage_question_options')->orderBy('position')->pluck('value')->all());

        // Replace semantics: the old rows are gone.
        $fresh->update(['settings' => ['questions' => [$questions[0]]]]);
        $this->assertSame(1, DB::table('hiring_stage_questions')->where('hiring_workflow_stage_id', $stage->id)->count());
        $this->assertSame(0, DB::table('hiring_stage_question_options')->count());
    }

    public function test_the_stage_json_keeps_its_shape_and_hides_the_plain_columns(): void
    {
        $stage = $this->stage(StageType::Interview);
        $array = HiringWorkflowStage::query()->withCount('applicants')->findOrFail($stage->id)->toArray();

        $this->assertEqualsCanonicalizing(
            ['id', 'hiring_workflow_id', 'position', 'name', 'type', 'settings', 'created_at', 'updated_at', 'applicants_count'],
            array_keys($array),
        );
        $this->assertSame(['location' => 'In store', 'min_notice_hours' => 2], $array['settings']);
    }

    public function test_settings_follow_the_stage_type(): void
    {
        $documents = $this->stage(StageType::Documents);
        $this->assertSame(['document_template_ids' => []], $documents->settings);
        $this->assertSame([], $this->stage(StageType::Review)->settings);

        $one = DB::table('document_templates')->insertGetId(['name' => 'A', 'body' => 'a', 'created_at' => now(), 'updated_at' => now()]);
        $two = DB::table('document_templates')->insertGetId(['name' => 'B', 'body' => 'b', 'created_at' => now(), 'updated_at' => now()]);

        $documents->update(['settings' => ['document_template_ids' => [$two, $one]]]);
        $this->assertSame(['document_template_ids' => [$two, $one]], HiringWorkflowStage::query()->findOrFail($documents->id)->settings);

        // Becoming another type with empty settings clears the rows.
        $documents->update(['type' => StageType::Review, 'settings' => []]);
        $this->assertSame(0, DB::table('hiring_stage_document_templates')->count());
    }

    public function test_conditions_keep_their_value_types(): void
    {
        $conditions = ['match' => 'any', 'rules' => [
            ['field' => 'answers.availability', 'op' => 'in', 'value' => ['weekends', 'open']],
            ['field' => 'days_in_stage', 'op' => 'gte', 'value' => 3],
            ['field' => 'answers.rating', 'op' => 'gt', 'value' => 2.5],
            ['field' => 'source', 'op' => 'equals', 'value' => '3'],
            ['field' => 'answers.age_18', 'op' => 'equals', 'value' => true],
            ['field' => 'email', 'op' => 'not_empty'],
        ]];

        $automation = $this->automation($this->stage(StageType::Review), ['conditions' => $conditions]);

        $this->assertSame($conditions, HiringAutomation::query()->findOrFail($automation->id)->conditions);
        $this->assertSame('any', DB::table('hiring_automations')->where('id', $automation->id)->value('condition_match'));

        // No conditions at all reads as null, and clears the rows.
        $automation->update(['conditions' => null]);
        $this->assertNull(HiringAutomation::query()->findOrFail($automation->id)->conditions);
        $this->assertSame(0, DB::table('hiring_automation_conditions')->where('hiring_automation_id', $automation->id)->count());
        $this->assertSame(0, DB::table('hiring_automation_condition_values')->count());
    }

    public function test_actions_are_read_back_per_type_and_replaced_on_write(): void
    {
        $stage = $this->stage(StageType::Review);
        $template = MessageTemplate::query()->create(['name' => 'T', 'subject' => 's', 'body' => 'b']);
        $document = DB::table('document_templates')->insertGetId(['name' => 'A', 'body' => 'a', 'created_at' => now(), 'updated_at' => now()]);

        $actions = [
            ['type' => 'move_to_stage', 'stage_id' => $stage->id],
            ['type' => 'reject', 'reason' => 'No'],
            ['type' => 'send_email', 'message_template_id' => $template->id],
            ['type' => 'notify_roles', 'roles' => ['Hiring Manager', 'Store Manager'], 'title' => 'T', 'body' => ''],
            ['type' => 'assign_owner', 'user_id' => 51],
            ['type' => 'send_documents', 'document_template_ids' => [$document]],
        ];

        $automation = $this->automation($stage, ['actions' => $actions]);
        $this->assertSame($actions, HiringAutomation::query()->findOrFail($automation->id)->actions);

        $automation->update(['actions' => [['type' => 'reject', 'reason' => 'Later']]]);
        $this->assertSame([['type' => 'reject', 'reason' => 'Later']], HiringAutomation::query()->findOrFail($automation->id)->actions);
        $this->assertSame(1, DB::table('hiring_automation_actions')->where('hiring_automation_id', $automation->id)->count());
        $this->assertSame(0, DB::table('hiring_automation_action_roles')->count());
        $this->assertSame(0, DB::table('hiring_automation_action_documents')->count());
    }

    public function test_the_automation_json_keeps_its_shape(): void
    {
        $automation = $this->automation($this->stage(StageType::Collect), [
            'name' => 'Shape',
            'conditions' => ['match' => 'all', 'rules' => [['field' => 'email', 'op' => 'not_empty']]],
        ]);

        $array = HiringAutomation::query()->findOrFail($automation->id)->toArray();

        $this->assertEqualsCanonicalizing(
            ['id', 'hiring_workflow_stage_id', 'name', 'trigger', 'conditions', 'actions', 'delay_minutes', 'idle_hours', 'is_active', 'position', 'created_at', 'updated_at'],
            array_keys($array),
        );
    }

    public function test_a_deleted_stage_leaves_a_move_action_without_a_target(): void
    {
        $workflow = $this->makeWorkflow();
        $stages = $workflow->stages;
        $screen = $stages->firstWhere('type', StageType::Review);
        $interview = $stages->firstWhere('type', StageType::Interview);

        $automation = $this->automation($screen, ['actions' => [['type' => 'move_to_stage', 'stage_id' => $interview->id]]]);
        $interview->delete();

        $this->assertSame([['type' => 'move_to_stage', 'stage_id' => null]], HiringAutomation::query()->findOrFail($automation->id)->actions);
    }

    public function test_the_catalog_does_not_query_more_with_more_workflows(): void
    {
        $this->makeWorkflow();

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(HiringWorkflowService::class)->catalog();

            return count(DB::getQueryLog());
        };

        $one = $count();

        $this->makeWorkflow();
        $this->makeWorkflow();

        $this->assertSame($one, $count());
    }
}
