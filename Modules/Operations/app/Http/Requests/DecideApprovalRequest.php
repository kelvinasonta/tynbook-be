<?php

namespace Modules\Operations\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DecideApprovalRequest extends FormRequest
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
            'decision' => ['required_without:status', 'in:approved,rejected'],
            'status' => ['required_without:decision', 'in:approved,rejected'],
            'decision_note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
