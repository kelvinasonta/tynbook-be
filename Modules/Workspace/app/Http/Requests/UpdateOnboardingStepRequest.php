<?php

namespace Modules\Workspace\Http\Requests;

use Modules\Workspace\Services\OnboardingService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOnboardingStepRequest extends FormRequest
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
        return match ((string) $this->input('step', '')) {
            'business_info' => [
                'name' => ['required', 'string', 'max:255'],
                'industry' => ['nullable', 'string', 'max:64'],
                'email' => ['required', 'email', 'max:255'],
                'phone' => ['required', 'string', 'max:32'],
                'address' => ['required', 'string', 'max:500'],
                'rc_number' => ['nullable', 'string', 'max:64'],
                'tagline' => ['nullable', 'string', 'max:160'],
                'website' => ['nullable', 'url', 'max:255'],
            ],
            'branding' => [
                'brand_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            ],
            'currency_tax' => [
                'currency' => ['required', Rule::in(array_column(OnboardingService::supportedCurrencies(), 'code'))],
                'vat_registered' => ['required', 'boolean'],
                'default_vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'wht_agent' => ['required', 'boolean'],
                'default_wht_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'tin' => ['nullable', 'string', 'max:64'],
                'tax_office' => ['nullable', 'string', 'max:120'],
                'invoice_prefix' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9-]+$/'],
            ],
            'banking' => [
                'bank_name' => ['required', 'string', 'max:120'],
                'account_number' => ['required', 'string', 'max:20'],
                'account_name' => ['required', 'string', 'max:255'],
                'paystack_payment_link' => ['nullable', 'url', 'max:500'],
            ],
            'templates' => [
                'invoice_template_id' => ['required', 'integer'],
                'receipt_template_id' => ['required', 'integer'],
                'brand_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            ],
            default => [],
        };
    }
}
