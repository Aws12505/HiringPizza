<?php

namespace Database\Seeders;

use App\Enums\AutomationTrigger;
use App\Enums\StageType;
use App\Models\DocumentTemplate;
use App\Models\HiringAutomation;
use App\Models\HiringWorkflow;
use App\Models\MessageTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The standard hourly-crew workflow: Applied -> Screen -> Interview ->
 * Paperwork -> Hired / Rejected, with one automation that rejects applicants
 * who say they are under 18. run() also adds the standard message templates
 * and the automations that send them (addStandardAutomations). Safe to run
 * twice.
 */
class HiringWorkflowSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(HiringDocumentTemplateSeeder::class);

        $workflow = HiringWorkflow::query()->where('name', 'Hourly crew')->first() ?? $this->create();

        $this->addStandardDocuments($workflow);
        $this->addStandardAutomations($workflow);
    }

    /**
     * Gives the Paperwork stage the standard document templates when it has
     * none yet (an admin's own choice is never overwritten).
     */
    public function addStandardDocuments(HiringWorkflow $workflow): void
    {
        $paperwork = $workflow->stages()->where('type', StageType::Documents->value)->first();

        if (! $paperwork || ! empty($paperwork->settings['document_template_ids'] ?? [])) {
            return;
        }

        $ids = DocumentTemplate::query()
            ->whereIn('name', HiringDocumentTemplateSeeder::NAMES)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $paperwork->update(['settings' => [...($paperwork->settings ?? []), 'document_template_ids' => $ids]]);
    }

    /**
     * Builds a fresh copy of the standard workflow (without the message
     * templates and the emailing automations). Also what the test fixtures use.
     */
    public function create(string $name = 'Hourly crew'): HiringWorkflow
    {
        return DB::transaction(function () use ($name) {
            $workflow = HiringWorkflow::query()->create([
                'name' => $name,
                'description' => 'Standard hiring funnel for hourly crew.',
                'is_active' => true,
            ]);

            $stages = [
                ['Applied', StageType::Collect, ['questions' => [
                    ['key' => 'age_18', 'label' => 'Are you 18 or older?', 'type' => 'yes_no', 'required' => true, 'options' => [], 'help' => null],
                    ['key' => 'availability', 'label' => 'When are you available?', 'type' => 'select', 'required' => true, 'options' => ['weekdays', 'weekends', 'open'], 'help' => null],
                    ['key' => 'worked_pizza', 'label' => 'Have you worked at a pizza restaurant before?', 'type' => 'yes_no', 'required' => false, 'options' => [], 'help' => null],
                ]]],
                ['Screen', StageType::Review, []],
                ['Interview', StageType::Interview, ['location' => 'In store', 'min_notice_hours' => 2]],
                ['Paperwork', StageType::Documents, ['document_template_ids' => []]],
                ['Hired', StageType::Hired, []],
                ['Rejected', StageType::Rejected, []],
            ];

            foreach ($stages as $index => [$stageName, $type, $settings]) {
                $stage = $workflow->stages()->create([
                    'position' => $index + 1,
                    'name' => $stageName,
                    'type' => $type,
                    'settings' => $settings,
                ]);

                if ($type === StageType::Collect) {
                    $stage->automations()->create([
                        'name' => 'Reject under 18',
                        'trigger' => AutomationTrigger::AnswersSubmitted,
                        'conditions' => [
                            'match' => 'all',
                            'rules' => [['field' => 'answers.age_18', 'op' => 'equals', 'value' => 'no']],
                        ],
                        'actions' => [['type' => 'reject', 'reason' => 'Must be 18 or older']],
                        'delay_minutes' => 0,
                        'is_active' => true,
                        'position' => 0,
                    ]);
                }
            }

            return $workflow;
        });
    }

    /**
     * The standard message templates, and the automations that send them:
     * Applied sends "Application received" (and "Not moving forward" with the
     * under-18 rejection), Interview and Paperwork send their invite, and an
     * applicant waiting 72 hours in Screen pings the hiring managers. Stages are
     * found by type, automations by name, so running it again changes nothing.
     */
    public function addStandardAutomations(HiringWorkflow $workflow): void
    {
        DB::transaction(function () use ($workflow) {
            $templates = [];

            foreach ([
                'Application received' => [
                    'Thanks for applying, {{first_name}}',
                    '<p>Hi {{first_name}},</p><p>Thanks for applying for {{opening}} at store {{store}}. We received your application and will be in touch soon.</p>'
                        .'<p>You can follow your application any time here: <a href="{{portal_link}}">{{portal_link}}</a></p>',
                ],
                'Interview invite' => [
                    'Book your interview for {{opening}}',
                    '<p>Hi {{first_name}},</p><p>We would like to meet you. Please pick a time that suits you for your {{opening}} interview:</p>'
                        .'<p><a href="{{portal_link}}">Book my interview</a></p>',
                ],
                'Paperwork ready' => [
                    'Your paperwork is ready, {{first_name}}',
                    '<p>Hi {{first_name}},</p><p>Your new-hire paperwork for {{opening}} is ready. Please fill it out and sign it here:</p>'
                        .'<p><a href="{{portal_link}}">Open my paperwork</a></p>',
                ],
                'Not moving forward' => [
                    'Your application for {{opening}}',
                    '<p>Hi {{first_name}},</p><p>Thank you for your interest in {{opening}}. We are not able to move your application forward at this time.</p>'
                        .'<p>We wish you the best.</p>',
                ],
            ] as $name => [$subject, $body]) {
                $templates[$name] = MessageTemplate::query()->firstOrCreate(
                    ['name' => $name],
                    ['subject' => $subject, 'body' => $body],
                );
            }

            $stages = $workflow->stages;
            $applied = $stages->first();
            $screen = $stages->firstWhere('type', StageType::Review);
            $interview = $stages->firstWhere('type', StageType::Interview);
            $paperwork = $stages->firstWhere('type', StageType::Documents);

            $email = fn (string $template) => ['type' => 'send_email', 'message_template_id' => $templates[$template]->id];

            // The under-18 rule also tells the applicant.
            $underAge = $applied?->automations()
                ->where('trigger', AutomationTrigger::AnswersSubmitted->value)
                ->where('name', 'Reject under 18')
                ->first();

            if ($underAge && ! collect($underAge->actions)->contains(fn (array $action) => $action['type'] === 'send_email')) {
                $underAge->update(['actions' => [...$underAge->actions, $email('Not moving forward')]]);
            }

            $entered = AutomationTrigger::EnteredStage->value;

            $standard = [
                [$applied, 'Application received', $entered, [$email('Application received')], null, 1],
                [$interview, 'Interview invite', $entered, [$email('Interview invite')], null, 0],
                [$paperwork, 'Paperwork ready', $entered, [$email('Paperwork ready')], null, 0],
                [$screen, 'Waiting in Screen', AutomationTrigger::Idle->value, [[
                    'type' => 'notify_roles',
                    'roles' => ['Hiring Manager'],
                    'title' => '{{full_name}} waiting 3 days in Screen',
                    'body' => '{{full_name}} has been in Screen for 3 days for {{opening}}.',
                ]], 72, 0],
            ];

            foreach ($standard as [$stage, $name, $trigger, $actions, $idleHours, $position]) {
                if (! $stage) {
                    continue;
                }

                HiringAutomation::query()->firstOrCreate(
                    ['hiring_workflow_stage_id' => $stage->id, 'name' => $name],
                    [
                        'trigger' => $trigger,
                        'conditions' => null,
                        'actions' => $actions,
                        'delay_minutes' => 0,
                        'idle_hours' => $idleHours,
                        'is_active' => true,
                        'position' => $position,
                    ],
                );
            }
        });
    }
}
