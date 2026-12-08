<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreRecurringInvoiceRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:160'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'template_id' => ['nullable', 'integer', 'exists:document_templates,id'],
            'frequency' => ['required', 'in:weekly,monthly,quarterly,yearly,custom'],
            'custom_interval_days' => ['nullable', 'required_if:frequency,custom', 'integer', 'min:1', 'max:365'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'due_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'auto_send_email' => ['nullable', 'boolean'],
            'send_reminders' => ['nullable', 'boolean'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_category' => ['nullable', 'string', 'max:80'],
            'discount_type' => ['nullable', 'in:none,fixed,percent'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_fixed_kobo' => ['nullable', 'integer', 'min:0'],
            'early_discount_enabled' => ['nullable', 'boolean'],
            'early_discount_rate' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['nullable', 'integer', 'min:0', 'max:180'],
            'late_fee_enabled' => ['nullable', 'boolean'],
            'late_fee_type' => ['nullable', 'in:percent,fixed'],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'late_fee_fixed_kobo' => ['nullable', 'integer', 'min:0'],
            'late_fee_grace_days' => ['nullable', 'integer', 'min:0', 'max:180'],
            'late_fee_max_kobo' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.catalog_item_id' => ['nullable', 'integer', 'exists:catalog_items,id'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price_kobo' => ['required', 'integer', 'min:0'],
            'items.*.tax_treatment' => ['nullable', 'in:taxable,zero_rated,exempt'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:32'],
            'items.*.discount_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
