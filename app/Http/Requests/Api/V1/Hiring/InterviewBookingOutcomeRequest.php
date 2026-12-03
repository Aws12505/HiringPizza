<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\BookingStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InterviewBookingOutcomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in([
                BookingStatus::Attended->value,
                BookingStatus::NoShow->value,
                BookingStatus::Cancelled->value,
            ])],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
