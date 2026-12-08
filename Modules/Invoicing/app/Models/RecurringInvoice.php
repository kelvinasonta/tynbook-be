<?php

namespace Modules\Invoicing\Models;

use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringInvoice extends Model
{
    use HasFactory, HasPublicUuid;

    public const FREQ_WEEKLY = 'weekly';
    public const FREQ_MONTHLY = 'monthly';
    public const FREQ_QUARTERLY = 'quarterly';
    public const FREQ_YEARLY = 'yearly';
    public const FREQ_CUSTOM = 'custom';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'business_id',
        'customer_id',
        'template_id',
        'created_by',
        'title',
        'frequency',
        'custom_interval_days',
        'start_date',
        'end_date',
        'next_billing_date',
        'last_billed_at',
        'due_days',
        'status',
        'auto_send_email',
        'send_reminders',
        'vat_rate',
        'wht_rate',
        'wht_category',
        'discount_type',
        'discount_value',
        'discount_fixed_kobo',
        'early_discount_enabled',
        'early_discount_rate',
        'early_discount_days',
        'late_fee_enabled',
        'late_fee_type',
        'late_fee_value',
        'late_fee_fixed_kobo',
        'late_fee_grace_days',
        'late_fee_max_kobo',
        'items',
        'notes',
        'payment_instructions',
        'generated_count',
        'last_error',
        'paused_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'custom_interval_days' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'next_billing_date' => 'date:Y-m-d',
            'last_billed_at' => 'datetime',
            'due_days' => 'integer',
            'auto_send_email' => 'boolean',
            'send_reminders' => 'boolean',
            'vat_rate' => 'float',
            'wht_rate' => 'float',
            'discount_value' => 'float',
            'discount_fixed_kobo' => 'integer',
            'early_discount_enabled' => 'boolean',
            'early_discount_rate' => 'float',
            'early_discount_days' => 'integer',
            'late_fee_enabled' => 'boolean',
            'late_fee_value' => 'float',
            'late_fee_fixed_kobo' => 'integer',
            'late_fee_grace_days' => 'integer',
            'late_fee_max_kobo' => 'integer',
            'items' => 'array',
            'generated_count' => 'integer',
            'paused_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'recurring_invoice_id');
    }
}
