<?php

namespace Modules\Workspace\Models;

use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Shared\Models\AuditLog;
use Modules\Subscription\Models\SubscriptionPayment;

use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\SoftDeletes;

class Business extends Model
{
    use HasFactory, HasPublicUuid, SoftDeletes;

    protected $fillable = [
        'owner_id',
        'uuid',
        'name',
        'slug',
        'rc_number',
        'tin',
        'tax_office',
        'email',
        'phone',
        'address',
        'logo_path',
        'brand_color',
        'accent_color',
        'tagline',
        'website',
        'bank_name',
        'account_number',
        'account_name',
        'paystack_payment_link',
        'preferred_payment_gateway',
        'paystack_public_key',
        'paystack_secret_key',
        'bachs_secret_key',
        'bachs_webhook_secret',
        'flutterwave_public_key',
        'flutterwave_secret_key',
        'flutterwave_encryption_key',
        'flutterwave_webhook_secret',
        'paystack_customer_code',
        'paystack_subscription_code',
        'default_vat_rate',
        'vat_registered',
        'default_wht_rate',
        'wht_agent',
        'invoice_prefix',
        'currency',
        'credit_limit_mode',
        'einvoice_mode',
        'einvoice_provider',
        'einvoice_endpoint_url',
        'einvoice_client_id',
        'einvoice_api_secret',
        'whatsapp_mode',
        'whatsapp_token',
        'whatsapp_app_secret',
        'whatsapp_phone_number_id',
        'whatsapp_api_version',
        'whatsapp_template_namespace',
        'owner_daily_brief_enabled',
        'owner_daily_brief_hour',
        'owner_daily_brief_timezone',
        'termii_api_key',
        'termii_sender_id',
        'termii_channel',
        'notification_preferences',
        'invoice_preferences',
        'early_discount_enabled',
        'early_discount_rate',
        'early_discount_days',
        'late_fee_enabled',
        'late_fee_type',
        'late_fee_value',
        'late_fee_fixed_kobo',
        'late_fee_grace_days',
        'late_fee_max_kobo',
        'plan',
        'subscription_status',
        'trial_ends_at',
        'plan_started_at',
        'plan_renews_at',
        'grace_ends_at',
        'cancelled_at',
        'pending_downgrade_plan',
        'failed_payment_attempts',
        'paystack_email_token',
        'status',
        'industry',
        'tenant_schema',
        'tenant_provisioned_at',
        'enabled_modules',
        'focus_mode',
        'onboarding_completed_at',
        'onboarding_dismissed_at',
        'onboarding_step',
        'onboarding_state',
        'audit_retention_days',
        'closure_requested_at',
        'closure_scheduled_for',
        'closure_reason',
        'closed_by',
    ];

    protected $hidden = [
        'paystack_secret_key',
        'bachs_secret_key',
        'bachs_webhook_secret',
        'flutterwave_secret_key',
        'flutterwave_encryption_key',
        'flutterwave_webhook_secret',
        'einvoice_api_secret',
        'whatsapp_token',
        'whatsapp_app_secret',
        'termii_api_key',
        'paystack_email_token',
        'logo_path',
    ];

    protected $appends = [
        'logo_url',
        'has_einvoice_credentials',
        'has_whatsapp_credentials',
        'has_whatsapp_app_secret',
        'has_termii_credentials',
        'has_flutterwave_credentials',
        'onboarding_completed',
    ];

    protected static function booted(): void
    {
        static::creating(function (Business $business): void {

            if (empty($business->uuid)) {
                $business->uuid = (string) Str::uuid();
            }

            if (empty($business->slug)) {
                $business->slug = static::generateUniqueSlug($business->name);
            }
        });
    }

    public static function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'organization';
        $slug = $base;
        $counter = 2;

        while (static::query()
            ->when($ignoreId !== null, fn($q) => $q->where('id', '!=', $ignoreId))
            ->where('slug', $slug)
            ->exists()
        ) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (empty($this->logo_path) || empty($this->uuid)) {
            return null;
        }

        $version = $this->updated_at?->timestamp ?? 1;

        return "/api/public/organizations/{$this->uuid}/logo?v={$version}";
    }

    public function getHasEinvoiceCredentialsAttribute(): bool
    {
        return ! empty($this->einvoice_endpoint_url) && ! empty($this->einvoice_api_secret);
    }

    public function getHasWhatsappCredentialsAttribute(): bool
    {
        return ! empty($this->whatsapp_token) && ! empty($this->whatsapp_phone_number_id);
    }

    public function getHasWhatsappAppSecretAttribute(): bool
    {
        return ! empty($this->whatsapp_app_secret);
    }

    public function getHasTermiiCredentialsAttribute(): bool
    {
        return ! empty($this->termii_api_key);
    }

    public function getHasFlutterwaveCredentialsAttribute(): bool
    {
        return ! empty($this->flutterwave_secret_key);
    }

    public function getOnboardingCompletedAttribute(): bool
    {
        return $this->onboarding_completed_at !== null;
    }

    protected function casts(): array
    {
        return [
            'default_vat_rate' => 'float',
            'vat_registered' => 'boolean',
            'default_wht_rate' => 'float',
            'wht_agent' => 'boolean',
            'early_discount_enabled' => 'boolean',
            'early_discount_rate' => 'float',
            'early_discount_days' => 'integer',
            'late_fee_enabled' => 'boolean',
            'late_fee_value' => 'float',
            'late_fee_fixed_kobo' => 'integer',
            'late_fee_grace_days' => 'integer',
            'late_fee_max_kobo' => 'integer',
            'owner_daily_brief_enabled' => 'boolean',
            'owner_daily_brief_hour' => 'integer',
            'notification_preferences' => 'array',
            'invoice_preferences' => 'array',
            'trial_ends_at' => 'datetime',
            'plan_started_at' => 'datetime',
            'plan_renews_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_payment_attempts' => 'integer',
            'tenant_provisioned_at' => 'datetime',
            'enabled_modules' => 'array',
            'onboarding_completed_at' => 'datetime',
            'onboarding_dismissed_at' => 'datetime',
            'onboarding_step' => 'integer',
            'onboarding_state' => 'array',
            'audit_retention_days' => 'integer',
            'closure_requested_at' => 'datetime',
            'closure_scheduled_for' => 'datetime',
            'closed_by' => 'integer',
            'paystack_secret_key' => 'encrypted',
            'bachs_secret_key' => 'encrypted',
            'bachs_webhook_secret' => 'encrypted',
            'flutterwave_secret_key' => 'encrypted',
            'flutterwave_encryption_key' => 'encrypted',
            'flutterwave_webhook_secret' => 'encrypted',
            'einvoice_api_secret' => 'encrypted',
            'whatsapp_token' => 'encrypted',
            'whatsapp_app_secret' => 'encrypted',
            'termii_api_key' => 'encrypted',
            'paystack_email_token' => 'encrypted',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['role', 'role_id', 'status', 'permission_overrides', 'suspended_at'])
            ->withTimestamps();
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function chaserRules(): HasMany
    {
        return $this->hasMany(ChaserRule::class);
    }

    public function chaserLogs(): HasMany
    {
        return $this->hasMany(ChaserLog::class);
    }

    public function subscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function documentTemplates(): HasMany
    {
        return $this->hasMany(DocumentTemplate::class);
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(CatalogItem::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    public function recurringInvoices(): HasMany
    {
        return $this->hasMany(RecurringInvoice::class);
    }
}
