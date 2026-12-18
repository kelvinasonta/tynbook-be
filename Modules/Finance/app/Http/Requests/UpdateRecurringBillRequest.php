<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRecurringBillRequest extends FormRequest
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
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'category' => ['sometimes', 'required', 'string', 'max:80'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'amount_kobo' => ['sometimes', 'required', 'integer', 'min:1'],
            'tax_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_rate_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'frequency' => ['sometimes', 'required', 'in:weekly,monthly,quarterly,yearly'],
            'next_run_date' => ['sometimes', 'required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
