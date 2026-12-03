<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\AutomationTrigger;
use App\Enums\StageType;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantEvent;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Services\Hiring\ApplicantPipelineService;
use App\Services\Hiring\AutomationEngine;
use App\Services\Hiring\MergeFields;
use App\Services\Hiring\PortalToken;
use App\Support\RichText;
use Database\Seeders\HiringWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The outbox row is the assertion target; publishing needs a broker.
        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
    }

    private function stage(HiringWorkflow $workflow, StageType $type)
    {
        return $workflow->stages()->where('type', $type->value)->firstOrFail();
    }

    public function test_migrations_create_every_hiring_table(): void
    {
        foreach ([
            'hiring_workflows', 'hiring_workflow_stages', 'hiring_automations', 'hiring_automation_runs',
            'job_openings', 'applicants', 'applicant_events', 'message_templates', 'interview_slots',
            'interview_bookings', 'document_templates', 'applicant_documents',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }
    }

    public function test_seeder_creates_a_valid_workflow(): void
    {
        (new HiringWorkflowSeeder)->run();
        // Safe to run twice.
        (new HiringWorkflowSeeder)->run();

        $this->assertSame(1, HiringWorkflow::query()->count());

        $workflow = HiringWorkflow::query()->firstOrFail();
        $types = $workflow->stages->pluck('type')->map->value->all();

        $this->assertSame(['collect', 'review', 'interview', 'documents', 'hired', 'rejected'], $types);
        $this->assertSame('Applied', $workflow->firstStage()->name);
        $this->assertSame(StageType::Collect, $workflow->firstStage()->type);
        $this->assertSame(StageType::Hired, $workflow->hiredStage()->type);
        $this->assertSame(StageType::Rejected, $workflow->rejectedStage()->type);
        $this->assertSame(1, collect($types)->filter(fn ($t) => $t === 'hired')->count());
        $this->assertSame(1, collect($types)->filter(fn ($t) => $t === 'rejected')->count());

        $questions = collect($workflow->firstStage()->settings['questions'])->pluck('key')->all();
        $this->assertSame(['age_18', 'availability', 'worked_pizza'], $questions);

        // run() also seeds the emailing automations (see HiringWorkflowSeeder::addStandardAutomations).
        $automation = $workflow->firstStage()->automations()->where('name', 'Reject under 18')->sole();
        $this->assertSame(AutomationTrigger::AnswersSubmitted, $automation->trigger);
        $this->assertSame('answers.age_18', $automation->conditions['rules'][0]['field']);
        $this->assertSame('reject', $automation->actions[0]['type']);
    }

    public function test_move_to_changes_stage_and_writes_timeline_and_outbox(): void
    {
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($this->makeStore(), $workflow);
        $applicant = $this->makeApplicant($opening);
        $screen = $this->stage($workflow, StageType::Review);

        $engine = $this->mock(AutomationEngine::class);
        $engine->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'entered_stage');

        $moved = app(ApplicantPipelineService::class)->moveTo($applicant, $screen, 'user', 9);

        $this->assertSame($screen->id, $moved->hiring_workflow_stage_id);
        $this->assertSame(ApplicantStatus::Active, $moved->status);
        $this->assertNotNull($moved->fresh()->last_activity_at);

        $event = ApplicantEvent::query()->where('applicant_id', $applicant->id)->sole();
        $this->assertSame('stage_changed', $event->type);
        $this->assertSame('user', $event->actor);
        $this->assertSame(9, $event->user_id);
        $this->assertSame($screen->id, $event->data['to_stage_id']);

        $outbox = HiringOutboxEvent::query()->where('subject', 'hiring.v1.applicant.stage_changed')->sole();
        $this->assertSame($applicant->id, $outbox->payload['data']['applicant_id']);
        $this->assertSame('03759-00001', $outbox->payload['data']['store_number']);
        Queue::assertPushed(PublishOutboxEventJob::class, 1);
    }

    public function test_hired_and_rejected_stages_set_status_and_timestamps(): void
    {
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($this->makeStore(), $workflow);
        $pipeline = app(ApplicantPipelineService::class);

        $hired = $pipeline->moveTo($this->makeApplicant($opening), $this->stage($workflow, StageType::Hired), 'user', 9);
        $this->assertSame(ApplicantStatus::Hired, $hired->fresh()->status);
        $this->assertNotNull($hired->fresh()->hired_at);

        $rejected = $pipeline->moveTo($this->makeApplicant($opening), $this->stage($workflow, StageType::Rejected), 'user', 9, 'No show');
        $fresh = $rejected->fresh();
        $this->assertSame(ApplicantStatus::Rejected, $fresh->status);
        $this->assertNotNull($fresh->rejected_at);
        $this->assertSame('No show', $fresh->rejected_reason);
        $this->assertSame(['stage_changed', 'rejected'], $fresh->events()->orderBy('id')->pluck('type')->all());

        // Moving back out of a final stage reactivates the applicant.
        $back = $pipeline->moveTo($fresh, $this->stage($workflow, StageType::Review), 'user', 9);
        $this->assertSame(ApplicantStatus::Active, $back->fresh()->status);
        $this->assertNull($back->fresh()->rejected_at);
        $this->assertNull($back->fresh()->rejected_reason);
    }

    public function test_reject_moves_to_the_rejected_stage(): void
    {
        $workflow = $this->makeWorkflow();
        $applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $workflow));

        $result = app(ApplicantPipelineService::class)->reject($applicant, 'Must be 18 or older', 'system');

        $this->assertSame($this->stage($workflow, StageType::Rejected)->id, $result->hiring_workflow_stage_id);
        $this->assertSame(ApplicantStatus::Rejected, $result->fresh()->status);
        $this->assertSame('Must be 18 or older', $result->fresh()->rejected_reason);
    }

    public function test_merge_fields_escape_html(): void
    {
        $workflow = $this->makeWorkflow();
        $applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $workflow, ['title' => 'Driver']), [
            'first_name' => '<b>Ava</b>',
            'last_name' => 'O\'Neil & Co',
        ]);

        $html = MergeFields::render('Hi {{first_name}} {{ last_name }} - {{opening}} @ {{store}} {{unknown}}', $applicant);
        $this->assertSame('Hi &lt;b&gt;Ava&lt;/b&gt; O&#039;Neil &amp; Co - Driver @ 03759-00001 {{unknown}}', $html);

        $plain = MergeFields::render('{{full_name}}', $applicant, [], false);
        $this->assertSame("<b>Ava</b> O'Neil & Co", $plain);

        $this->assertSame('x&lt;y', MergeFields::render('{{interview_time}}', $applicant, ['interview_time' => 'x<y', 'interview_location' => '']));

        $link = MergeFields::render('{{portal_link}}', $applicant);
        $this->assertSame('https://portal.test/applicant/'.$applicant->portal_token, $link);
    }

    public function test_rich_text_strips_scripts_and_handlers_but_keeps_merge_and_field_tokens(): void
    {
        $dirty = '<p onclick="steal()">Hello {{first_name}}<script>alert(1)</script></p>'
            .'<p>Sign: [[field:sig]]</p>'
            .'<a href="javascript:alert(1)">bad</a> <a href="https://example.com">ok</a> <a href="{{portal_link}}">portal</a>'
            .'<img src="x" onerror="alert(1)"><strong>bold</strong>';

        $clean = RichText::clean($dirty);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('alert(1)</', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('<img', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('{{first_name}}', $clean);
        $this->assertStringContainsString('[[field:sig]]', $clean);
        $this->assertStringContainsString('<strong>bold</strong>', $clean);
        $this->assertStringContainsString('href="https://example.com"', $clean);
        $this->assertStringContainsString('href="{{portal_link}}"', $clean);
    }

    public function test_portal_token_round_trip(): void
    {
        $workflow = $this->makeWorkflow();
        $token = PortalToken::issue();

        $this->assertSame(40, strlen($token['plain']));
        $this->assertSame(hash('sha256', $token['plain']), $token['hash']);

        $applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $workflow, ['slug' => 'crew-1']), [
            'portal_token' => $token['plain'],
            'portal_token_hash' => $token['hash'],
        ]);

        $this->assertSame($applicant->id, PortalToken::find($token['plain'])->id);
        $this->assertNull(PortalToken::find('nope'));
        $this->assertNull(PortalToken::find(''));
        $this->assertSame('https://portal.test/applicant/'.$token['plain'], PortalToken::url($applicant));
        $this->assertSame('https://portal.test/apply/crew-1', PortalToken::applyUrl('crew-1'));

        // The plain token is encrypted at rest and never serialised.
        $this->assertNotSame($token['plain'], $applicant->getRawOriginal('portal_token'));
        $this->assertArrayNotHasKey('portal_token', $applicant->toArray());
        $this->assertArrayNotHasKey('portal_token_hash', $applicant->toArray());
        $this->assertArrayNotHasKey('resume_path', $applicant->toArray());
    }

    public function test_document_values_are_encrypted_and_hidden(): void
    {
        $workflow = $this->makeWorkflow();
        $applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $workflow));

        $document = ApplicantDocument::query()->create([
            'applicant_id' => $applicant->id,
            'name' => 'W-4',
            'body' => '<p>[[field:ssn]]</p>',
            'fields' => [['key' => 'ssn', 'label' => 'SSN', 'type' => 'ssn', 'required' => true, 'prefill' => null]],
            'values' => ['ssn' => '123-45-6789'],
        ]);

        $this->assertSame(['ssn' => '123-45-6789'], $document->fresh()->values);
        $this->assertStringNotContainsString('123-45-6789', (string) $document->getRawOriginal('values'));
        $this->assertArrayNotHasKey('values', $document->toArray());
    }

    public function test_public_and_staff_routes_register(): void
    {
        $names = collect(app('router')->getRoutes()->getRoutes())->map->getName()->filter()->all();

        foreach ([
            'api.v1.stores.openings.index', 'api.v1.stores.applicants.move', 'api.v1.public.openings.apply',
            'api.v1.openings.index', 'api.v1.hiring-workflows.stages.automations.sync',
        ] as $name) {
            $this->assertContains($name, $names);
        }

        $apply = app('router')->getRoutes()->getByName('api.v1.public.openings.apply');
        $this->assertContains('throttle:public', $apply->gatherMiddleware());
        $this->assertContains('throttle:public-apply', $apply->gatherMiddleware());
        $this->assertNotContains('auth.token.store', $apply->gatherMiddleware());
    }
}
