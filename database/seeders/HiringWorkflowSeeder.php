<?php

namespace Database\Seeders;

use App\Enums\AutomationTrigger;
use App\Enums\StageType;
use App\Models\HiringWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The standard hourly-crew workflow: Applied -> Screen -> Interview ->
 * Paperwork -> Hired / Rejected, with one automation that rejects applicants
 * who say they are under 18. Safe to run twice.
 */
class HiringWorkflowSeeder extends Seeder
{
    public function run(): void
    {
        if (HiringWorkflow::query()->where('name', 'Hourly crew')->exists()) {
            return;
        }

        $this->create();
    }

    /**
     * Builds a fresh copy of the standard workflow. Also what the test fixtures use.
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
}
