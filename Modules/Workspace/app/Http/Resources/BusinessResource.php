<?php

namespace Modules\Workspace\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \Modules\Workspace\Models\Business
 */
class BusinessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'industry' => $this->industry,
            'website' => $this->website,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'rc_number' => $this->rc_number,
            'tin' => $this->tin,
            'tax_office' => $this->tax_office,
            'tagline' => $this->tagline,
            'logo_url' => $this->logo_url,
            'brand_color' => $this->brand_color,
            'accent_color' => $this->accent_color,
            'currency' => $this->currency,
            'invoice_prefix' => $this->invoice_prefix,
            'vat_registered' => (bool) $this->vat_registered,
            'default_vat_rate' => $this->default_vat_rate,
            'wht_agent' => (bool) $this->wht_agent,
            'default_wht_rate' => $this->default_wht_rate,
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'account_name' => $this->account_name,
            'paystack_payment_link' => $this->paystack_payment_link,
            'preferred_payment_gateway' => $this->preferred_payment_gateway ?: 'paystack',
            'paystack_public_key' => $this->paystack_public_key,
            'has_paystack_credentials' => ! empty($this->paystack_secret_key),
            'has_bachs_credentials' => ! empty($this->bachs_secret_key),
            'flutterwave_public_key' => $this->flutterwave_public_key,
            'has_flutterwave_credentials' => ! empty($this->flutterwave_secret_key),
            'plan' => $this->plan,
            'subscription_status' => $this->subscription_status,
            'trial_ends_at' => $this->trial_ends_at,
            'pending_downgrade_plan' => $this->pending_downgrade_plan,
            'plan_renews_at' => $this->plan_renews_at,
            'cancelled_at' => $this->cancelled_at,
            'status' => $this->status,
            'onboarding_step' => $this->onboarding_step,
            'onboarding_completed_at' => $this->onboarding_completed_at,
            'enabled_modules' => $this->enabled_modules,
            'focus_mode' => $this->focus_mode,
            'whatsapp_mode' => $this->whatsapp_mode ?: 'platform_default',
            'has_whatsapp_credentials' => (bool) $this->has_whatsapp_credentials,
            'has_whatsapp_app_secret' => (bool) $this->has_whatsapp_app_secret,
            'has_termii_credentials' => (bool) $this->has_termii_credentials,
            'owner_daily_brief_enabled' => (bool) $this->owner_daily_brief_enabled,
            'owner_daily_brief_hour' => (int) ($this->owner_daily_brief_hour ?? 8),
            'owner_daily_brief_timezone' => $this->owner_daily_brief_timezone ?: 'Africa/Lagos',
            'created_at' => $this->created_at,
        ];
    }
}
