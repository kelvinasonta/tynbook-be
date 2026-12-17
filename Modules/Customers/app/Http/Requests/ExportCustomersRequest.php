<?php

namespace Modules\Customers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ExportCustomersRequest extends FormRequest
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
            'format' => ['nullable', 'in:csv,xlsx'],
            'segment' => ['nullable', 'in:all,active,owing,business,individual,portal'],
            'limit' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'sort' => ['nullable', 'in:newest,name_asc,balance_desc'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string'],
        ];
    }
}
