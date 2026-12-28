<?php

namespace Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \Modules\Auth\Models\User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'whatsapp_phone' => $this->whatsapp_phone,
            'whatsapp_verified_at' => $this->whatsapp_verified_at,
            'avatar_url' => $this->avatar_url,
            'timezone' => $this->timezone,
            'oauth_provider' => $this->oauth_provider,
            'has_password' => ! empty($this->password),
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'is_super_admin' => $this->when((bool) $this->is_super_admin, true),
            //'active_business_id' => $this->activeBusiness()?->uuid,
            'last_login_at' => $this->last_login_at,
            'created_at' => $this->created_at,
        ];
    }
}
