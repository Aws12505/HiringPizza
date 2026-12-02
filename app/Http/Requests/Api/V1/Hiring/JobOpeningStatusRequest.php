<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\OpeningStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JobOpeningStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(OpeningStatus::class)],
        ];
    }
}
