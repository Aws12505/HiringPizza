<?php

namespace Tests\Feature\Hiring;

use App\Enums\DocumentStatus;
use App\Enums\StageType;
use App\Models\Applicant;
use App\Models\DocumentTemplate;
use App\Models\HiringOutboxEvent;
use App\Models\HiringWorkflow;
use App\Models\User;
use App\Services\Hiring\ApplicantPipelineService;
use App\Services\Hiring\AutomationEngine;
use Database\Seeders\HiringDocumentTemplateSeeder;
use Database\Seeders\HiringWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

/**
 * Where the pieces meet: a documents stage sends its templates on entry, a
 * staff send emails the applicant, and both owner paths write one event shape.
 */
class StageDocumentsTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private HiringWorkflow $workflow;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();

        $this->workflow = $this->makeWorkflow();
        $this->applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->workflow));
    }

    private function template(string $name): DocumentTemplate
    {
        return DocumentTemplate::query()->create([
            'name' => $name,
            'body' => '<p>[[field:sig]]</p>',
            'fields' => [['key' => 'sig', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null]],
        ]);
    }

    private function paperworkWith(array $templateIds)
    {
        $paperwork = $this->workflow->stages()->where('type', StageType::Documents->value)->firstOrFail();
        $paperwork->update(['settings' => ['document_template_ids' => $templateIds]]);

        return $paperwork->fresh();
    }

    private function emails()
    {
        return HiringOutboxEvent::query()->where('subject', 'notifications.v1.email.send')->orderBy('id')->get();
    }

    public function test_entering_a_documents_stage_sends_its_templates(): void
    {
        $a = $this->template('Handbook');
        $b = $this->template('Payroll');
        $paperwork = $this->paperworkWith([$a->id, $b->id]);

        app(ApplicantPipelineService::class)->moveTo($this->applicant, $paperwork, 'user', 9);

        $this->assertSame(['Handbook', 'Payroll'], $this->applicant->documents()->orderBy('id')->pluck('name')->all());
        $this->assertSame(1, $this->applicant->events()->where('type', 'documents_sent')->count());
    }

    public function test_re_entering_does_not_resend_completed_or_open_documents(): void
    {
        $a = $this->template('Handbook');
        $b = $this->template('Payroll');
        $paperwork = $this->paperworkWith([$a->id, $b->id]);
        $pipeline = app(ApplicantPipelineService::class);

        $pipeline->moveTo($this->applicant, $paperwork, 'user', 9);
        $this->applicant->documents()->where('name', 'Handbook')->update(['status' => DocumentStatus::Completed->value]);

        $pipeline->moveTo($this->applicant, $this->workflow->stages()->where('type', StageType::Interview->value)->firstOrFail(), 'user', 9);
        $pipeline->moveTo($this->applicant, $paperwork, 'user', 9);

        $this->assertSame(2, $this->applicant->documents()->count());
    }

    public function test_documents_are_in_place_before_the_stage_automations_run(): void
    {
        $a = $this->template('Handbook');
        $paperwork = $this->paperworkWith([$a->id]);
        $seen = null;

        $this->mock(AutomationEngine::class, function ($mock) use (&$seen) {
            $mock->shouldReceive('fire')->andReturnUsing(function (Applicant $applicant) use (&$seen) {
                $seen = $applicant->documents()->count();
            });
        });

        app(ApplicantPipelineService::class)->moveTo($this->applicant, $paperwork, 'user', 9);

        $this->assertSame(1, $seen);
    }

    public function test_a_staff_send_emails_the_portal_link_once(): void
    {
        $a = $this->template('Handbook');
        $url = '/api/v1/stores/03759-00001/applicants/'.$this->applicant->id.'/documents';

        $this->postJson($url, ['document_template_ids' => [$a->id]], $this->headers())->assertCreated();
        $this->postJson($url, ['document_template_ids' => [$a->id]], $this->headers())->assertCreated();

        $email = $this->emails()->sole()->payload['data'];
        $this->assertSame('applicant_message', $email['template']);
        $this->assertStringContainsString('https://portal.test/applicant/', $email['users'][0]['data']['body_html']);
    }

    public function test_the_seeder_gives_paperwork_the_standard_documents_once(): void
    {
        $this->seed(HiringWorkflowSeeder::class);
        $this->seed(HiringWorkflowSeeder::class);

        $workflow = HiringWorkflow::query()->where('name', 'Hourly crew')->sole();
        $paperwork = $workflow->stages()->where('type', StageType::Documents->value)->sole();
        $expected = DocumentTemplate::query()->whereIn('name', HiringDocumentTemplateSeeder::NAMES)->orderBy('id')->pluck('id')->all();

        $this->assertCount(3, $expected);
        $this->assertSame($expected, $paperwork->settings['document_template_ids']);
        $this->assertSame(3, DocumentTemplate::query()->count());
    }

    public function test_automation_owner_change_uses_the_staff_event_shape(): void
    {
        $first = User::query()->create(['id' => 51, 'name' => 'Sam', 'email' => 'sam@example.com']);
        $second = User::query()->create(['id' => 52, 'name' => 'Kim', 'email' => 'kim@example.com']);
        $this->applicant->forceFill(['owner_user_id' => $first->id])->save();
        $collect = $this->workflow->stages()->where('type', StageType::Collect->value)->firstOrFail();
        $collect->automations()->delete();
        $collect->automations()->create([
            'name' => 'Give to Kim',
            'trigger' => 'answers_submitted',
            'actions' => [['type' => 'assign_owner', 'user_id' => $second->id]],
            'delay_minutes' => 0,
            'is_active' => true,
            'position' => 0,
        ]);

        app(AutomationEngine::class)->fire($this->applicant->fresh(), 'answers_submitted');

        $event = $this->applicant->events()->where('type', 'owner_changed')->sole();
        $this->assertSame(
            ['from_user_id' => $first->id, 'from_name' => 'Sam', 'to_user_id' => $second->id, 'to_name' => 'Kim'],
            $event->data,
        );
    }
}
