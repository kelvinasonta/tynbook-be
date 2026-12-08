<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreBankTransactionRequest extends FormRequest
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
            'external_ref' => ['nullable', 'string', 'max:120'],
            'transaction_date' => ['required', 'date'],
            'direction' => ['required', 'in:credit,debit'],
            'amount_kobo' => ['required', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:255'],
            'counterparty_name' => ['nullable', 'string', 'max:160'],
        ];
    }
}
