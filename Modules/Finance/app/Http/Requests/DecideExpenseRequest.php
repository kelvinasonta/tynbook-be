<?php

namespace Modules\Finance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DecideExpenseRequest extends FormRequest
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
            'decision' => ['required_without:approve', 'nullable', 'in:approved,paid,rejected'],
            'approve' => ['required_without:decision', 'nullable', 'boolean'],
            'mark_paid' => ['nullable', 'boolean'],
            'decision_note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
