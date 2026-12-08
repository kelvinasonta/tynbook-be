<?php

namespace Modules\Customers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ImportCustomersRequest extends FormRequest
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
            'file' => ['required', 'file', 'extensions:csv,txt,tsv,xlsx', 'max:5120'],
            'encoding' => ['nullable', 'string', 'in:auto,UTF-8,Windows-1252,ISO-8859-1,UTF-16LE'],
            'sheet' => ['nullable', 'string', 'max:255'],
            'duplicate_mode' => ['nullable', 'string', 'in:skip,overwrite,create_new'],
            'field_map' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
