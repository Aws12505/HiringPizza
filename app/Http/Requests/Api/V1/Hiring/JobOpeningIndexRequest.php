<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\OpeningStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JobOpeningIndexRequest extends FormRequest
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

            'status' => ['sometimes', Rule::enum(OpeningStatus::class)],
            'q' => ['sometimes', 'string', 'max:120'],

            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
