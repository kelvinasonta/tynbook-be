<?php

namespace Modules\Customers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerRequest extends FormRequest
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
            'customer_type' => ['nullable', 'in:business,individual'],
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'work_phone' => ['nullable', 'string', 'max:32'],
            'currency' => ['nullable', 'in:NGN,USD,GBP,EUR,GHS,KES'],
            'tin' => ['nullable', 'string', 'max:64'],
            'bank_account_number' => ['nullable', 'string', 'max:24', 'regex:/^[0-9]{6,24}$/'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'website' => ['nullable', 'url', 'max:255'],
            'department' => ['nullable', 'string', 'max:120'],
            'designation' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:500'],
            'credit_limit_kobo' => ['nullable', 'integer', 'min:0'],
            'credit_limit_mode' => ['nullable', 'in:warn,block,owner_approval'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'portal_enabled' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'custom_fields' => ['nullable', 'array', 'max:25'],
            'custom_fields.*' => ['nullable', 'string', 'max:500'],
        ];
    }
}
