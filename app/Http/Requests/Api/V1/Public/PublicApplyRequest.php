<?php

namespace App\Http\Requests\Api\V1\Public;

use App\Models\JobOpening;
use App\Services\Hiring\PublicApplyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class PublicApplyRequest extends FormRequest
{
    private const FILE_RULES = ['file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'];

    private ?JobOpening $opening = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * 404 / 410 come before any field validation.
     */
    protected function prepareForValidation(): void
    {
        $this->opening = app(PublicApplyService::class)->findOpen((string) $this->route('slug'));
    }

    public function opening(): JobOpening
    {
        return $this->opening;
    }

    /**
     * A bot filled the hidden field: nothing is validated or created.
     */
    public function isHoneypot(): bool
    {
        return filled($this->input('website'));
    }

    public function rules(): array
    {
        if ($this->isHoneypot()) {
            return [];
        }

        $service = app(PublicApplyService::class);
        $questions = $service->questionsOf($this->opening->workflow()->firstOrFail()->firstStage());

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40', PublicApplyService::phoneRule()],
            'source' => ['nullable', 'string', 'max:50'],
            'resume' => ['nullable', ...self::FILE_RULES],
            // Issued by GET openings/{slug}; proves the page was open for a while.
            'form_token' => ['bail', 'required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($service): void {
                $error = $service->formTokenError($this->opening, $value);

                if ($error !== null) {
                    $fail($error);
                }
            }],
            ...$service->questionRules($questions),
        ];
    }

    public function messages(): array
    {
        return [
            'form_token.required' => 'Please reload the page and try again.',
            'form_token.string' => 'Please reload the page and try again.',
        ];
    }

    /**
     * @return array<string, UploadedFile>
     */
    public function answerFiles(): array
    {
        return collect((array) $this->file('answers_files', []))
            ->filter(fn ($file) => $file instanceof UploadedFile)
            ->all();
    }
}
