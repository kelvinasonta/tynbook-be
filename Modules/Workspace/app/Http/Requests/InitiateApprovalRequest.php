<?php

namespace Modules\Workspace\Http\Requests;

use Modules\Workspace\Services\ApprovalWorkflowService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InitiateApprovalRequest extends FormRequest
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
        $validKeys = array_column(ApprovalWorkflowService::actionCatalog(), 'action_key');

        return [
            'action_key' => ['required', Rule::in($validKeys)],
            'subject_type' => ['required', 'in:invoice,quote,expense,purchase_order'],
            'subject_id' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
