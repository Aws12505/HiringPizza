<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Either one slot (starts_at + ends_at) or a series (dates[] + start_time +
 * end_time + slot_minutes, read in the hiring time zone).
 */
class InterviewSlotStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'starts_at' => ['required_without:dates', 'prohibits:dates', 'date', 'after:now'],
            'ends_at' => ['required_with:starts_at', 'date', 'after:starts_at'],

            'dates' => ['required_without:starts_at', 'array', 'min:1'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required_with:dates', 'date_format:H:i'],
            'end_time' => ['required_with:dates', 'date_format:H:i', 'after:start_time'],
            'slot_minutes' => ['required_with:dates', 'integer', 'between:10,240'],

            'location' => ['nullable', 'string', 'max:255'],
            'capacity' => ['sometimes', 'integer', 'between:1,50'],
            'job_opening_id' => ['nullable', 'integer'],
            'interviewer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
