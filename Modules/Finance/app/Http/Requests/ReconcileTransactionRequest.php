<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReconcileTransactionRequest extends FormRequest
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
            'reconciled_type' => ['required_without:status', 'nullable', 'in:payment,expense,income,ignored'],
            'status' => ['required_without:reconciled_type', 'nullable', 'in:ignored'],
            'reconciled_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
