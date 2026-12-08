<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreInventoryItemRequest extends FormRequest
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
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'catalog_item_id' => ['nullable', 'integer', 'min:1'],
            'sku' => ['nullable', 'string', 'max:64'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:80'],
            'unit' => ['nullable', 'string', 'max:32'],
            'tracking_mode' => ['nullable', 'in:none,lot,serial'],
            'costing_method' => ['nullable', 'in:wac,fifo'],
            'is_kit' => ['sometimes', 'boolean'],
            'abc_class' => ['nullable', 'in:A,B,C'],
            'weight_grams' => ['nullable', 'integer', 'min:0'],
            'preferred_supplier_id' => ['nullable', 'integer', 'min:1'],
            'quantity_on_hand' => ['nullable', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'safety_stock' => ['nullable', 'numeric', 'min:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0'],
            'unit_cost_kobo' => ['nullable', 'integer', 'min:0'],
            'selling_price_kobo' => ['nullable', 'integer', 'min:0'],
            'responsible_user_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'kit_components' => ['nullable', 'array'],
            'kit_components.*.component_item_id' => ['required', 'integer', 'min:1'],
            'kit_components.*.quantity' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
