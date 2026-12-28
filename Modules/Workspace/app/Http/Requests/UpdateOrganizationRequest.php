<?php

namespace Modules\Workspace\Http\Requests;

use Modules\Workspace\Models\Business;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrganizationRequest extends FormRequest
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
        $organization = $this->route('organization');
        $organizationId = $organization instanceof Business ? $organization->id : $organization;

        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:120', 'alpha_dash', Rule::unique('businesses', 'slug')->ignore($organizationId)],
            'rc_number' => ['nullable', 'string', 'max:64'],
            'tin' => ['nullable', 'string', 'max:64'],
            'tax_office' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:500'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:20'],
            'account_name' => ['nullable', 'string', 'max:255'],
            'paystack_payment_link' => ['nullable', 'url', 'max:500'],
            'preferred_payment_gateway' => ['nullable', 'in:paystack,bachs,flutterwave'],
            'paystack_public_key' => ['nullable', 'string', 'max:255'],
            'paystack_secret_key' => ['nullable', 'string', 'max:500'],
            'clear_paystack_secret_key' => ['nullable', 'boolean'],
            'bachs_secret_key' => ['nullable', 'string', 'max:500'],
            'bachs_webhook_secret' => ['nullable', 'string', 'max:500'],
            'clear_bachs_secret_key' => ['nullable', 'boolean'],
            'flutterwave_public_key' => ['nullable', 'string', 'max:255'],
            'flutterwave_secret_key' => ['nullable', 'string', 'max:500'],
            'flutterwave_encryption_key' => ['nullable', 'string', 'max:500'],
            'flutterwave_webhook_secret' => ['nullable', 'string', 'max:500'],
            'clear_flutterwave_secret_key' => ['nullable', 'boolean'],
            'default_vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'vat_registered' => ['nullable', 'boolean'],
            'default_wht_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'wht_agent' => ['nullable', 'boolean'],
            'invoice_prefix' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9-]+$/'],
            'currency' => ['nullable', 'in:NGN,USD,GBP,EUR,GHS,KES'],
            'credit_limit_mode' => ['nullable', 'in:warn,block,owner_approval'],
            'einvoice_mode' => ['nullable', 'in:disabled,readiness,sandbox,production'],
            'einvoice_provider' => ['nullable', 'string', 'max:64'],
            'einvoice_endpoint_url' => ['nullable', 'url', 'max:500'],
            'einvoice_client_id' => ['nullable', 'string', 'max:160'],
            'einvoice_api_secret' => ['nullable', 'string', 'max:500'],
            'brand_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'tagline' => ['nullable', 'string', 'max:160'],
            'website' => ['nullable', 'url', 'max:255'],
        ];
    }
}
