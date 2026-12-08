<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReceivePurchaseOrderRequest extends FormRequest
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
            'record_expense' => ['sometimes', 'boolean'],
            'expense_category' => ['nullable', 'string', 'max:80'],
            'payment_method' => ['nullable', 'in:bank_transfer,cash,card,cheque,other'],
            'notes' => ['nullable', 'string', 'max:500'],
            'landed_cost_kobo' => ['nullable', 'integer', 'min:0'],
            'landed_cost_method' => ['nullable', 'in:value,quantity,weight'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity_received' => ['required', 'numeric', 'gt:0'],
            'items.*.lot_number' => ['nullable', 'string', 'max:64'],
            'items.*.expires_at' => ['nullable', 'date'],
            'items.*.serial_numbers' => ['nullable', 'array'],
            'items.*.serial_numbers.*' => ['required', 'string', 'max:80'],
        ];
    }
}
