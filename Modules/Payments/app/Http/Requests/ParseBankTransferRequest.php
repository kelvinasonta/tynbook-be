<?php

namespace Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ParseBankTransferRequest extends FormRequest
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
            'statement_csv' => ['required_without:alerts_text', 'nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'alerts_text' => ['required_without:statement_csv', 'nullable', 'string', 'max:20000'],
        ];
    }
}
