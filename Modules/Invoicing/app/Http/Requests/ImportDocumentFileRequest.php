<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportDocumentFileRequest extends FormRequest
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
            'file' => ['required', 'file', 'extensions:csv,txt,tsv,xlsx', 'max:5120'],
            'encoding' => ['nullable', 'string', 'in:auto,UTF-8,Windows-1252,ISO-8859-1,UTF-16LE'],
            'sheet' => ['nullable', 'string', 'max:255'],
            'field_map' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
