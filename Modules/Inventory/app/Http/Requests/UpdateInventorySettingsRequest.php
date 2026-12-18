<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateInventorySettingsRequest extends FormRequest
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
            'default_costing_method' => ['sometimes', 'in:wac,fifo'],
            'oversell_policy' => ['sometimes', 'in:block,warn'],
            'require_po_approval' => ['sometimes', 'boolean'],
            'auto_reserve_on_order_confirm' => ['sometimes', 'boolean'],
        ];
    }
}
