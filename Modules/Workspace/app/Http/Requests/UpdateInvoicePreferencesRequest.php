<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateInvoicePreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'enable_discount' => ['required', 'boolean'],
            'enable_wht' => ['required', 'boolean'],
            'enable_lpo_number' => ['required', 'boolean'],
            'enable_approval_ref' => ['required', 'boolean'],
            'enable_wht_category' => ['required', 'boolean'],
            'enable_per_item_vat' => ['sometimes', 'boolean'],
            'enable_nrs_einvoicing' => ['sometimes', 'boolean'],
        ];
    }
}
