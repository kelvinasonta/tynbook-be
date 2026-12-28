<?php

namespace Modules\Auth\Models;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class User extends Authenticatable implements MustVerifyEmail
{

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUuid, Notifiable, SoftDeletes;

    protected $fillable = [
        'uuid',
        'name',
        'first_name',
        'last_name',
        'email',
        'whatsapp_phone',
        'whatsapp_verified_at',
        'whatsapp_active_business_id',
        'password',
        'email_verified_at',
        'oauth_provider',
        'oauth_provider_id',
        'avatar_url',
        'timezone',
        'active_business_id',
        'plan',
        'subscription_status',
        'plan_renews_at',
        'pending_downgrade_plan',
        'cancelled_at',
        'grace_ends_at',
        'paystack_customer_code',
        'paystack_subscription_code',
        'paystack_email_token',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'paystack_customer_code',
        'paystack_subscription_code',
        'paystack_email_token',
        'last_login_ip',
        'oauth_provider_id',
    ];

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public function ownedBusinesses(): HasMany
    {
        return $this->hasMany(Business::class, 'owner_id');
    }

    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class)
            ->withPivot(['role', 'role_id', 'status', 'permission_overrides', 'suspended_at'])
            ->withTimestamps();
    }

    public function activeBusinessRelation(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'active_business_id');
    }

    public function membershipFor(int $businessId): ?Business
    {
        return $this->businesses()->where('businesses.id', $businessId)->first();
    }

    public function isSuspendedInBusiness(int $businessId): bool
    {
        $membership = $this->membershipFor($businessId);

        return $membership !== null && ($membership->pivot?->status ?? 'active') === 'suspended';
    }

    public function belongsToBusiness(int $businessId): bool
    {
        $membership = $this->membershipFor($businessId);
        if ($membership !== null) {
            return ($membership->pivot?->status ?? 'active') !== 'suspended';
        }

        return $this->ownedBusinesses()->where('businesses.id', $businessId)->exists();
    }

    public function roleInBusiness(Business $business): ?string
    {
        if ($business->owner_id === $this->id) {
            return 'owner';
        }

        $membership = $this->membershipFor($business->id);
        if ($membership && ($membership->pivot?->status ?? 'active') !== 'suspended' && $membership->pivot?->role) {
            return (string) $membership->pivot->role;
        }

        return null;
    }

    public function activeBusiness(): ?Business
    {
        if ($this->active_business_id !== null) {
            if (! $this->isSuspendedInBusiness($this->active_business_id)) {
                $active = $this->businesses()
                    ->where('businesses.id', $this->active_business_id)
                    ->first()
                    ?? $this->ownedBusinesses()->where('businesses.id', $this->active_business_id)->first();

                if ($active !== null) {
                    return $active;
                }
            }
        }

        return $this->businesses()
            ->wherePivot('status', '!=', 'suspended')
            ->orderBy('businesses.id')
            ->first()
            ?? $this->ownedBusinesses()->orderBy('businesses.id')->first();
    }

    protected static function booted()
    {
        static::creating(function ($user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }

            if (empty($user->name) && (! empty($user->first_name) || ! empty($user->last_name))) {
                $user->name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            } elseif (! empty($user->name) && empty($user->first_name) && empty($user->last_name)) {
                $parts = preg_split('/\s+/', trim((string) $user->name), 2);
                $user->first_name = $parts[0] ?? null;
                $user->last_name = $parts[1] ?? null;
            }
        });
    }

    protected function name(): Attribute
    {
        return Attribute::get(function (?string $value): string {
            if ($value !== null && $value !== '') {
                return $value;
            }

            return trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));
        });
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && ! empty($this->two_factor_secret);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'is_suspended' => 'boolean',
            'last_login_at' => 'datetime',
            'plan_renews_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'grace_ends_at' => 'datetime',
        ];
    }
}
