<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreUomConversionRequest extends FormRequest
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
            'inventory_item_id' => ['nullable', 'integer', 'min:1'],
            'from_uom_id' => ['required', 'integer', 'min:1'],
            'to_uom_id' => ['required', 'integer', 'min:1'],
            'multiplier' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
