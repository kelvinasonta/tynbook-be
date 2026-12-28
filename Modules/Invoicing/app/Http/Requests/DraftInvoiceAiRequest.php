<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Invoicing\Models\Invoice;

class DraftInvoiceAiRequest extends FormRequest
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
            'prompt' => ['nullable', 'required_without:document', 'string', 'min:4', 'max:3000'],
            'document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'document_type' => ['nullable', 'in:'.Invoice::DOC_INVOICE.','.Invoice::DOC_QUOTATION.','.Invoice::DOC_PROFORMA],
            'timezone' => ['nullable', 'string', 'max:64'],
        ];
    }
}
