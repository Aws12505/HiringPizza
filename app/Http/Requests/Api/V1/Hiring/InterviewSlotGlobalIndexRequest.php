<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

class InterviewSlotGlobalIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'storeIds' => ['sometimes', 'array'],
            'storeIds.*' => ['required', 'string', 'max:50'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'job_opening_id' => ['sometimes', 'integer'],
        ];
    }
}
