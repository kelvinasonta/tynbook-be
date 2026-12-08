<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreVirtualAccountRequest extends FormRequest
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
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'account_name' => ['nullable', 'string', 'max:160'],
            'account_number' => ['nullable', 'digits:10'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', 'in:collectng_sandbox_va,paystack_titan'],
            'provider_reference' => ['nullable', 'string', 'max:120'],
            'currency' => ['nullable', 'string', 'max:8'],
        ];
    }
}
