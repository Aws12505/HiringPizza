<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

class InterviewSlotUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'starts_at' => ['sometimes', 'date', 'after:now'],
            'ends_at' => ['sometimes', 'date'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'capacity' => ['sometimes', 'integer', 'between:1,50'],
            'job_opening_id' => ['sometimes', 'nullable', 'integer'],
            'interviewer_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
