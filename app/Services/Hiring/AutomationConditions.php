<?php

namespace App\Services\Hiring;

use App\Models\Applicant;
use Illuminate\Support\Arr;

/**
 * Pure evaluator for an automation's `conditions` JSON:
 * {"match":"all"|"any","rules":[{"field":"answers.age_18","op":"equals","value":"no"}]}.
 *
 * Fields: answers.<key>, email, phone, source, days_in_stage. String compares
 * are case-insensitive. Missing or empty conditions always pass.
 */
class AutomationConditions
{
    public const FIELDS = ['email', 'phone', 'source', 'days_in_stage'];

    public const OPERATORS = ['equals', 'not_equals', 'contains', 'gt', 'gte', 'lt', 'lte', 'in', 'is_empty', 'not_empty'];

    public static function passes(?array $conditions, Applicant $applicant): bool
    {
        $rules = $conditions['rules'] ?? [];

        if (! is_array($rules) || $rules === []) {
            return true;
        }

        $any = ($conditions['match'] ?? 'all') === 'any';

        foreach ($rules as $rule) {
            $result = is_array($rule) && self::rulePasses($rule, $applicant);

            if ($any && $result) {
                return true;
            }

            if (! $any && ! $result) {
                return false;
            }
        }

        return ! $any;
    }

    public static function isValidField(string $field): bool
    {
        return in_array($field, self::FIELDS, true)
            || (str_starts_with($field, 'answers.') && strlen($field) > strlen('answers.'));
    }

    private static function rulePasses(array $rule, Applicant $applicant): bool
    {
        $actual = self::fieldValue((string) ($rule['field'] ?? ''), $applicant);
        $expected = $rule['value'] ?? null;

        return match ($rule['op'] ?? null) {
            'equals' => self::equals($actual, $expected),
            'not_equals' => ! self::equals($actual, $expected),
            'contains' => self::contains($actual, $expected),
            'in' => self::in($actual, $expected),
            'gt' => self::compare($actual, $expected, fn ($a, $b) => $a > $b),
            'gte' => self::compare($actual, $expected, fn ($a, $b) => $a >= $b),
            'lt' => self::compare($actual, $expected, fn ($a, $b) => $a < $b),
            'lte' => self::compare($actual, $expected, fn ($a, $b) => $a <= $b),
            'is_empty' => self::isEmpty($actual),
            'not_empty' => ! self::isEmpty($actual),
            default => false,
        };
    }

    private static function fieldValue(string $field, Applicant $applicant): mixed
    {
        if (str_starts_with($field, 'answers.')) {
            return Arr::get($applicant->answers ?? [], substr($field, strlen('answers.')));
        }

        return match ($field) {
            'email' => $applicant->email,
            'phone' => $applicant->phone,
            'source' => $applicant->source,
            'days_in_stage' => $applicant->stage_entered_at
                ? (int) floor($applicant->stage_entered_at->diffInDays(now(), false))
                : 0,
            default => null,
        };
    }

    /**
     * Lower-cased trimmed string; booleans read as yes/no like the apply form.
     */
    private static function norm(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        return mb_strtolower(trim((string) $value));
    }

    private static function equals(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual)) {
            $left = array_map([self::class, 'norm'], $actual);
            $right = array_map([self::class, 'norm'], Arr::wrap($expected));
            sort($left);
            sort($right);

            return $left === $right;
        }

        if ($actual === null || is_array($expected)) {
            return false;
        }

        if (is_numeric($actual) && is_numeric($expected)) {
            return (float) $actual === (float) $expected;
        }

        return self::norm($actual) === self::norm($expected);
    }

    private static function contains(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || is_array($expected)) {
            return false;
        }

        $needle = self::norm($expected);

        if (is_array($actual)) {
            return in_array($needle, array_map([self::class, 'norm'], $actual), true);
        }

        return $needle !== '' && str_contains(self::norm($actual), $needle);
    }

    private static function in(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || ! is_array($expected)) {
            return false;
        }

        $options = array_map([self::class, 'norm'], $expected);
        $values = is_array($actual) ? $actual : [$actual];

        foreach ($values as $value) {
            if (in_array(self::norm($value), $options, true)) {
                return true;
            }
        }

        return false;
    }

    private static function compare(mixed $actual, mixed $expected, callable $operator): bool
    {
        if (! is_numeric($actual) || ! is_numeric($expected)) {
            return false;
        }

        return (bool) $operator((float) $actual, (float) $expected);
    }

    private static function isEmpty(mixed $actual): bool
    {
        if (is_array($actual)) {
            return $actual === [];
        }

        return $actual === null || trim((string) $actual) === '';
    }
}
