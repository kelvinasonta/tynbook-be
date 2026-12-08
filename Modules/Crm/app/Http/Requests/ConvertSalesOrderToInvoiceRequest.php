<?php

namespace Modules\Crm\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ConvertSalesOrderToInvoiceRequest extends FormRequest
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
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'mark_sent' => ['nullable', 'boolean'],
            'template_id' => ['nullable', 'integer', 'exists:document_templates,id'],
            'lpo_number' => ['nullable', 'string', 'max:100'],
            'internal_approval_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'credit_override' => ['nullable', 'boolean'],
            'credit_override_reason' => ['nullable', 'string', 'max:500'],
            'request_owner_approval' => ['nullable', 'boolean'],
        ];
    }
}
