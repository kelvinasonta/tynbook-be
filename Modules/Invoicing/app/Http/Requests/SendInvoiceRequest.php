<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SendInvoiceRequest extends FormRequest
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
        return [
            'credit_override' => ['nullable', 'boolean'],
            'credit_override_reason' => ['nullable', 'string', 'max:500'],
            'request_owner_approval' => ['nullable', 'boolean'],
            'confirm_warnings' => ['nullable', 'boolean'],
        ];
    }
}
