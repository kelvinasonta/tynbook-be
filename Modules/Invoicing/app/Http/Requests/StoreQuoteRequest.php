<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreQuoteRequest extends FormRequest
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
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'template_id' => ['nullable', 'integer', 'exists:document_templates,id'],
            'document_type' => ['required', 'in:quotation,proforma'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'discount_type' => ['nullable', 'in:none,fixed,percent'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_kobo' => ['nullable', 'integer', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_category' => ['nullable', 'string', 'max:80'],
            'lpo_number' => ['nullable', 'string', 'max:100'],
            'internal_approval_ref' => ['nullable', 'string', 'max:100'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'mark_sent' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.catalog_item_id' => ['nullable', 'integer'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price_kobo' => ['required', 'integer', 'min:0'],
            'items.*.tax_treatment' => ['nullable', 'in:taxable,zero_rated,exempt'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:32'],
            'items.*.discount_kobo' => ['nullable', 'integer', 'min:0'],
            'items.*.is_optional' => ['nullable', 'boolean'],
            'items.*.is_selected' => ['nullable', 'boolean'],
        ];
    }
}
