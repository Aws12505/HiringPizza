<?php

namespace App\Http\Requests\Api\V1\Public;

use App\Models\Applicant;
use App\Services\Hiring\PublicApplyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;

class PublicAnswersRequest extends FormRequest
{
    private ?Applicant $applicant = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * 404 for an unknown token, 409 unless the applicant has questions to answer.
     */
    protected function prepareForValidation(): void
    {
        $service = app(PublicApplyService::class);
        $this->applicant = $service->findByToken((string) $this->route('token'));

        if ($service->nextStep($this->applicant) !== 'answer_questions') {
            throw new HttpResponseException(response()->json([
                'message' => 'There are no questions to answer right now.',
            ], 409));
        }
    }

    public function applicant(): Applicant
    {
        return $this->applicant;
    }

    public function rules(): array
    {
        $service = app(PublicApplyService::class);

        return $service->questionRules($service->questionsOf($this->applicant->stage));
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
