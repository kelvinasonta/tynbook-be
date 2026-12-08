<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AdjustStockRequest extends FormRequest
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
            'quantity_delta' => ['required', 'numeric'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'bin_id' => ['nullable', 'integer', 'min:1'],
            'movement_type' => ['nullable', 'in:adjustment,restock,sale,damage,return,transfer,opening_balance'],
            'reason_code' => ['nullable', 'in:damaged,shrinkage,expired,found,opening_balance,recount'],
            'reason' => ['nullable', 'string', 'max:255'],
            'allow_negative' => ['sometimes', 'boolean'],
            'unit_cost_kobo' => ['nullable', 'integer', 'min:0'],
            'lot_number' => ['nullable', 'string', 'max:64'],
            'expires_at' => ['nullable', 'date'],
            'reference_type' => ['nullable', 'string', 'max:48'],
            'reference_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
