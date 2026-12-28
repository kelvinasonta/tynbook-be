<?php

namespace Modules\Documents\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreDocumentVaultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $allowedFormats = 'pdf,png,jpg,jpeg,webp,csv,xlsx,docx,txt';

        return [
            'file' => ['required', 'file', "mimes:{$allowedFormats}", "extensions:{$allowedFormats}", 'max:10240'],
            'title' => ['nullable', 'string', 'max:180'],
            'folder' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_\-\s]+$/'],
            'entity_type' => ['nullable', 'string', 'max:48'],
            'entity_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('entity_id') && $this->input('entity_id') !== null) {
            $this->merge(['entity_id' => (string) $this->input('entity_id')]);
        }
    }
}
