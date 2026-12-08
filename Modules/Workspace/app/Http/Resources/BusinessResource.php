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
            'industry' => $this->industry,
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
            'plan' => $this->plan,
            'status' => $this->status,
            'onboarding_step' => $this->onboarding_step,
            'onboarding_completed_at' => $this->onboarding_completed_at,
            'enabled_modules' => $this->enabled_modules,
            'created_at' => $this->created_at,
        ];
    }
}
