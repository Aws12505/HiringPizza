<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

class ApplicantOwnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // null clears the owner; the key itself must be sent.
            'user_id' => ['present', 'nullable', 'integer', 'exists:users,id'],
        ];
    }
}
