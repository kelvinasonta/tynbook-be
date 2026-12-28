<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcceptQuoteSignatureRequest extends FormRequest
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
            'signature_name' => ['required', 'string', 'min:2', 'max:160'],
            'signature_title' => ['nullable', 'string', 'max:160'],
            'lpo_number' => ['nullable', 'string', 'max:100'],
            'auto_convert' => ['nullable', 'boolean'],
        ];
    }
}
