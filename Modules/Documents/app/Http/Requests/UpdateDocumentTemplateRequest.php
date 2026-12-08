<?php

namespace Modules\Documents\Http\Requests;

use Modules\Invoicing\Models\DocumentTemplate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDocumentTemplateRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', Rule::in(DocumentTemplate::TYPES)],
            'style' => ['sometimes', Rule::in(DocumentTemplate::STYLES)],
            'is_default' => ['sometimes', 'boolean'],
            'primary_color' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_color' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'show_logo' => ['sometimes', 'boolean'],
            'show_business_details' => ['sometimes', 'boolean'],
            'show_tax_breakdown' => ['sometimes', 'boolean'],
            'show_payment_instructions' => ['sometimes', 'boolean'],
            'show_signature' => ['sometimes', 'boolean'],
            'custom_business_name' => ['nullable', 'string', 'max:255'],
            'custom_address' => ['nullable', 'string', 'max:500'],
            'custom_contact' => ['nullable', 'string', 'max:255'],
            'header_text' => ['nullable', 'string', 'max:255'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'footer_text' => ['nullable', 'string', 'max:1000'],
            'signature_name' => ['nullable', 'string', 'max:120'],
            'signature_title' => ['nullable', 'string', 'max:120'],
            'email_subject' => ['nullable', 'string', 'max:255'],
            'body_template' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
