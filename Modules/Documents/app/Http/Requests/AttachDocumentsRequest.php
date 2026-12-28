<?php

namespace Modules\Documents\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AttachDocumentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_ids' => ['required', 'array', 'min:1', 'max:50'],
            'document_ids.*' => ['required', 'integer', 'distinct'],
            'entity_type' => ['required', 'string', Rule::in(['invoice', 'quote'])],
            'entity_id' => ['required', 'string', 'max:64'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('entity_id') && $this->input('entity_id') !== null) {
            $this->merge(['entity_id' => (string) $this->input('entity_id')]);
        }
    }
}
