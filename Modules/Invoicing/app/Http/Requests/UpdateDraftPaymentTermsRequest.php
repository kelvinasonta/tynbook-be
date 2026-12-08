<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDraftPaymentTermsRequest extends FormRequest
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
            'early_discount_enabled' => ['nullable', 'boolean'],
            'early_discount_rate' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'late_fee_enabled' => ['nullable', 'boolean'],
            'late_fee_type' => ['nullable', 'in:percent,fixed'],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'late_fee_fixed_kobo' => ['nullable', 'integer', 'min:0'],
            'late_fee_grace_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'late_fee_max_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
