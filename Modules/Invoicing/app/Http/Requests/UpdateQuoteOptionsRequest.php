<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateQuoteOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'selected_item_ids' => ['present', 'array'],
            'selected_item_ids.*' => ['integer'],
        ];
    }
}
