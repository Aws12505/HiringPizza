<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplicantIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Global list only: store numbers. Empty or absent = every store.
            'storeIds' => ['sometimes', 'array'],
            'storeIds.*' => ['required', 'string', 'max:50'],

            'job_opening_id' => ['sometimes', 'integer'],
            'stage_id' => ['sometimes', 'integer'],
            // Defaults to active; "all" turns the filter off.
            'status' => ['sometimes', Rule::in(['active', 'hired', 'rejected', 'withdrawn', 'all'])],
            'q' => ['sometimes', 'string', 'max:120'],
            'owner_user_id' => ['sometimes', 'integer'],

            'sort' => ['sometimes', Rule::in(['newest', 'stage_entered_at'])],
            'sort_dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
