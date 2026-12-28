<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SubmitStockCountRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1'],
            'items.*.stock_count_item_id' => ['required', 'integer', 'min:1'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.reason_code' => ['nullable', 'in:damaged,shrinkage,expired,found,opening_balance,recount'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
