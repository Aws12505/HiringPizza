<?php

namespace App\Http\Requests\Api\V1\Hiring;

use App\Enums\DocumentFieldType;
use App\Support\RichText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create / update of a document template. The body and the field list must
 * agree: every [[field:key]] needs a field and every field must be placed in
 * the body exactly once.
 */
class DocumentTemplateRequest extends FormRequest
{
    private const PLACEHOLDER = '/\[\[field:([^\]\s]*)\]\]/';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:200000'],
            'fields' => ['present', 'array'],
            'fields.*.key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:150'],
            'fields.*.type' => ['required', Rule::enum(DocumentFieldType::class)],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.prefill' => ['nullable', Rule::in(['first_name', 'last_name', 'full_name', 'email', 'phone', 'today'])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $body = RichText::clean((string) $this->input('body'));
            preg_match_all(self::PLACEHOLDER, $body, $matches);
            $counts = array_count_values($matches[1]);

            $keys = [];

            foreach ($this->input('fields', []) as $index => $field) {
                $keys[$field['key']] = true;
                $count = $counts[$field['key']] ?? 0;

                if ($count !== 1) {
                    $validator->errors()->add(
                        "fields.{$index}.key",
                        $count === 0
                            ? "The field \"{$field['key']}\" does not appear in the body; add [[field:{$field['key']}]]."
                            : "The field \"{$field['key']}\" appears {$count} times in the body; it must appear exactly once."
                    );
                }
            }

            foreach (array_keys($counts) as $placeholder) {
                if (! isset($keys[$placeholder])) {
                    $validator->errors()->add('body', "The body uses [[field:{$placeholder}]] but there is no field with that key.");
                }
            }
        }];
    }

    /**
     * @return array{name:string,body:string,fields:array<int,array<string,mixed>>}
     */
    public function payload(): array
    {
        $data = $this->validated();

        return [
            'name' => $data['name'],
            'body' => RichText::clean($data['body']),
            'fields' => array_map(fn (array $field) => [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'required' => (bool) $field['required'],
                'prefill' => $field['prefill'] ?? null,
            ], $data['fields']),
        ];
    }
}
