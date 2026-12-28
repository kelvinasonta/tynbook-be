<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ThreeWayMatchPurchaseOrderRequest extends FormRequest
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
            'bill_id' => ['nullable', 'integer', 'min:1'],
            'waive_variance' => ['sometimes', 'boolean'],
            'bill_lines' => ['nullable', 'array'],
            'bill_lines.*.purchase_order_item_id' => ['required', 'integer', 'min:1'],
            'bill_lines.*.quantity_billed' => ['required', 'numeric', 'min:0'],
            'bill_lines.*.unit_cost_kobo' => ['required', 'integer', 'min:0'],
        ];
    }
}
