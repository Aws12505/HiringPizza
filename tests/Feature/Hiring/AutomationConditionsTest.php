<?php

namespace Tests\Feature\Hiring;

use App\Models\Applicant;
use App\Services\Hiring\AutomationConditions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AutomationConditionsTest extends TestCase
{
    private function applicant(array $attributes = []): Applicant
    {
        return new Applicant(array_merge([
            'email' => 'Ava.Rivera@Example.com',
            'phone' => '',
            'source' => 'Indeed',
            'answers' => [
                'age_18' => 'no',
                'availability' => 'Weekends',
                'shifts' => ['Morning', 'Night'],
                'years' => '3',
                'empty' => '',
            ],
            'stage_entered_at' => Carbon::parse('2026-12-02 12:00:00')->subDays(3)->subHours(5),
        ], $attributes));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-02 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function rules(): array
    {
        return [
            'equals, case-insensitive' => ['answers.age_18', 'equals', 'NO', true],
            'equals, different' => ['answers.age_18', 'equals', 'yes', false],
            'equals, missing answer' => ['answers.nope', 'equals', 'yes', false],
            'equals, numeric string' => ['answers.years', 'equals', 3, true],
            'equals on email' => ['email', 'equals', 'ava.rivera@example.com', true],
            'not_equals' => ['answers.age_18', 'not_equals', 'yes', true],
            'not_equals, same' => ['answers.age_18', 'not_equals', 'No', false],
            'not_equals, missing answer' => ['answers.nope', 'not_equals', 'yes', true],
            'contains on string' => ['email', 'contains', '@EXAMPLE', true],
            'contains on string, absent' => ['email', 'contains', 'gmail', false],
            'contains on array' => ['answers.shifts', 'contains', 'night', true],
            'contains on array, absent' => ['answers.shifts', 'contains', 'Evening', false],
            'contains on array is not a substring match' => ['answers.shifts', 'contains', 'Morn', false],
            'contains, missing' => ['answers.nope', 'contains', 'x', false],
            'gt' => ['answers.years', 'gt', 2, true],
            'gt, equal' => ['answers.years', 'gt', 3, false],
            'gte' => ['answers.years', 'gte', 3, true],
            'lt' => ['answers.years', 'lt', '4', true],
            'lte' => ['answers.years', 'lte', 2, false],
            'gt on text never passes' => ['answers.availability', 'gt', 1, false],
            'days_in_stage gte' => ['days_in_stage', 'gte', 3, true],
            'days_in_stage gt' => ['days_in_stage', 'gt', 3, false],
            'days_in_stage lt' => ['days_in_stage', 'lt', 4, true],
            'in on string' => ['source', 'in', ['indeed', 'Referral'], true],
            'in on string, absent' => ['source', 'in', ['Referral'], false],
            'in on array answer' => ['answers.shifts', 'in', ['Evening', 'night'], true],
            'in on array answer, absent' => ['answers.shifts', 'in', ['Evening'], false],
            'in without a list' => ['source', 'in', 'Indeed', false],
            'is_empty on blank phone' => ['phone', 'is_empty', null, true],
            'is_empty on blank answer' => ['answers.empty', 'is_empty', null, true],
            'is_empty on missing answer' => ['answers.nope', 'is_empty', null, true],
            'is_empty on filled' => ['email', 'is_empty', null, false],
            'not_empty on filled' => ['answers.shifts', 'not_empty', null, true],
            'not_empty on blank' => ['phone', 'not_empty', null, false],
            'unknown operator' => ['email', 'matches', 'x', false],
        ];
    }

    #[DataProvider('rules')]
    public function test_single_rule(string $field, string $op, mixed $value, bool $expected): void
    {
        $conditions = ['match' => 'all', 'rules' => [['field' => $field, 'op' => $op, 'value' => $value]]];

        $this->assertSame($expected, AutomationConditions::passes($conditions, $this->applicant()));
    }

    public function test_no_conditions_always_pass(): void
    {
        $this->assertTrue(AutomationConditions::passes(null, $this->applicant()));
        $this->assertTrue(AutomationConditions::passes([], $this->applicant()));
        $this->assertTrue(AutomationConditions::passes(['match' => 'all', 'rules' => []], $this->applicant()));
    }

    public function test_match_all_and_any(): void
    {
        $rules = [
            ['field' => 'answers.age_18', 'op' => 'equals', 'value' => 'no'],
            ['field' => 'source', 'op' => 'equals', 'value' => 'Referral'],
        ];

        $this->assertFalse(AutomationConditions::passes(['match' => 'all', 'rules' => $rules], $this->applicant()));
        $this->assertTrue(AutomationConditions::passes(['match' => 'any', 'rules' => $rules], $this->applicant()));
        // "all" is the default.
        $this->assertFalse(AutomationConditions::passes(['rules' => $rules], $this->applicant()));

        $none = [
            ['field' => 'answers.age_18', 'op' => 'equals', 'value' => 'yes'],
            ['field' => 'source', 'op' => 'equals', 'value' => 'Referral'],
        ];
        $this->assertFalse(AutomationConditions::passes(['match' => 'any', 'rules' => $none], $this->applicant()));
    }

    public function test_yes_no_booleans_read_as_yes_and_no(): void
    {
        $applicant = $this->applicant(['answers' => ['age_18' => false]]);

        $this->assertTrue(AutomationConditions::passes(
            ['rules' => [['field' => 'answers.age_18', 'op' => 'equals', 'value' => 'no']]],
            $applicant,
        ));
    }

    public function test_field_validity(): void
    {
        $this->assertTrue(AutomationConditions::isValidField('answers.age_18'));
        $this->assertTrue(AutomationConditions::isValidField('days_in_stage'));
        $this->assertFalse(AutomationConditions::isValidField('answers.'));
        $this->assertFalse(AutomationConditions::isValidField('first_name'));
    }
}
