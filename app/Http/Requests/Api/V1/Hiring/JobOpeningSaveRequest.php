<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\AvailabilityType;
use App\Enums\ShiftType;
use App\Models\JobOpening;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create and update share the same rules (PUT sends the whole opening).
 */
class JobOpeningSaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $current = $this->route('opening');

        // An opening already on a (since deactivated) workflow may keep it.
        $workflowExists = Rule::exists('hiring_workflows', 'id');
        if (! ($current instanceof JobOpening && (int) $this->input('hiring_workflow_id') === (int) $current->hiring_workflow_id)) {
            $workflowExists = $workflowExists->where('is_active', true);
        }

        return [
            'title' => ['required', 'string', 'max:255'],
            'position_id' => ['nullable', 'integer', 'exists:positions,id'],
            'hiring_workflow_id' => ['required', 'integer', $workflowExists],
            'description' => ['nullable', 'string'],
            'location_label' => ['nullable', 'string', 'max:255'],
            'pay_min' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'pay_max' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'pay_period' => ['nullable', Rule::in(['hour', 'year'])],
            'employment_type' => ['nullable', Rule::in(['W2', '1099'])],
            'shift_type' => ['nullable', Rule::enum(ShiftType::class)],
            'availability_type' => ['nullable', Rule::enum(AvailabilityType::class)],
            'opens_at' => ['nullable', 'date'],
            'closes_at' => ['nullable', 'date'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $min = $this->input('pay_min');
                $max = $this->input('pay_max');

                if (is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
                    $validator->errors()->add('pay_max', 'The pay max must be greater than or equal to the pay min.');
                }

                $opens = $this->input('opens_at');
                $closes = $this->input('closes_at');

                if ($opens && $closes && ! $validator->errors()->hasAny(['opens_at', 'closes_at'])
                    && strtotime((string) $closes) < strtotime((string) $opens)) {
                    $validator->errors()->add('closes_at', 'The closes at must be after the opens at.');
                }
            },
        ];
    }
}
