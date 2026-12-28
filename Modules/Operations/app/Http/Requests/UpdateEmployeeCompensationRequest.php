<?php

namespace Modules\Operations\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmployeeCompensationRequest extends FormRequest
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
            'base_salary_kobo' => ['required', 'integer', 'min:0'],
            'housing_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'transport_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'other_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:32'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'pension_pin' => ['nullable', 'string', 'max:64'],
            'paye_enabled' => ['sometimes', 'boolean'],
            'pension_enabled' => ['sometimes', 'boolean'],
            'nhf_enabled' => ['sometimes', 'boolean'],
        ];
    }
}
