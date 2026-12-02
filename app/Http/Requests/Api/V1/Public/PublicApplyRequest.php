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
            'started_at' => ['required', 'numeric', function (string $attribute, mixed $value, \Closure $fail): void {
                if ((int) (microtime(true) * 1000) - (float) $value < 3000) {
                    $fail('The form was submitted too quickly.');
                }
            }],
            ...$service->questionRules($questions),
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
