<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWorkspaceFocusRequest extends FormRequest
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
            'focus_mode' => ['required', 'in:bank_bookkeeping,invoicing_bills,inventory_sales,full_accounting'],
        ];
    }
}
