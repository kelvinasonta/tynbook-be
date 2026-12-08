<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRecurringInvoiceRequest extends FormRequest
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
            'title' => ['sometimes', 'string', 'max:160'],
            'customer_id' => ['sometimes', 'integer', 'exists:customers,id'],
            'template_id' => ['nullable', 'integer', 'exists:document_templates,id'],
            'frequency' => ['sometimes', 'in:weekly,monthly,quarterly,yearly,custom'],
            'custom_interval_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'next_billing_date' => ['sometimes', 'date'],
            'due_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'auto_send_email' => ['sometimes', 'boolean'],
            'send_reminders' => ['sometimes', 'boolean'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_category' => ['nullable', 'string', 'max:80'],
            'discount_type' => ['sometimes', 'in:none,fixed,percent'],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'discount_fixed_kobo' => ['sometimes', 'integer', 'min:0'],
            'early_discount_enabled' => ['sometimes', 'boolean'],
            'early_discount_rate' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'late_fee_enabled' => ['sometimes', 'boolean'],
            'late_fee_type' => ['sometimes', 'in:percent,fixed'],
            'late_fee_value' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'late_fee_fixed_kobo' => ['sometimes', 'integer', 'min:0'],
            'late_fee_grace_days' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'late_fee_max_kobo' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.catalog_item_id' => ['nullable', 'integer', 'exists:catalog_items,id'],
            'items.*.description' => ['required_with:items', 'string', 'max:255'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit_price_kobo' => ['required_with:items', 'integer', 'min:0'],
            'items.*.tax_treatment' => ['nullable', 'in:taxable,zero_rated,exempt'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:32'],
            'items.*.discount_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
