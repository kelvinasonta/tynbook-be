<?php

namespace Modules\Operations\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ImportProjectTimeLogsRequest extends FormRequest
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
            'file' => ['required_without:csv', 'file', 'max:2048'],
            'csv' => ['required_without:file', 'string', 'max:500000'],
        ];
    }
}
