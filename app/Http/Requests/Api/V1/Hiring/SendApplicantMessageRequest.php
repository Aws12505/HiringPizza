<?php

namespace App\Http\Requests\Api\V1\Hiring;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Either a saved template or a subject and body written on the spot.
 */
class SendApplicantMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'message_template_id' => ['nullable', 'integer', 'exists:message_templates,id', 'required_without:subject'],
            'subject' => ['nullable', 'string', 'max:200', 'required_without:message_template_id'],
            'body' => ['nullable', 'string', 'max:50000', 'required_with:subject'],
        ];
    }
}
