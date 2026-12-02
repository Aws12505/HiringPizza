<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff booking an applicant, and the applicant booking themselves.
 */
class InterviewBookingStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'interview_slot_id' => ['required', 'integer', 'exists:interview_slots,id'],
        ];
    }
}
