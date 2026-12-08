<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreExpenseRequest extends FormRequest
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
            'entry_type' => ['nullable', 'in:expense,bill'],
            'title' => ['required', 'string', 'max:180'],
            'category' => ['required', 'string', 'max:80'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'is_billable' => ['nullable', 'boolean'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'amount_kobo' => ['required', 'integer', 'min:1'],
            'tax_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_rate_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'expense_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:32'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'submit_for_approval' => ['nullable', 'boolean'],
            'mark_paid' => ['nullable', 'boolean'],
        ];
    }
}
