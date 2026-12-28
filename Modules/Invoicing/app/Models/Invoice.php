<?php

namespace Modules\Invoicing\Models;

use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Models\ChaserLog;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Shared\Services\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use HasFactory, HasPublicUuid;

    public const DOC_INVOICE = 'invoice';

    public const DOC_QUOTATION = 'quotation';

    public const DOC_PROFORMA = 'proforma';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_VOID = 'void';

    public const APPROVAL_PENDING = 'pending';

    public const APPROVAL_SENT = 'sent';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_CONVERTED = 'converted';

    public const CREDIT_PENDING = 'pending_approval';

    public const CREDIT_APPROVED = 'approved';

    public const CREDIT_REJECTED = 'rejected';

    public const TAX_TAXABLE = 'taxable';

    public const TAX_ZERO_RATED = 'zero_rated';

    public const TAX_EXEMPT = 'exempt';

    public const EINVOICE_NOT_SUBMITTED = 'not_submitted';

    public const EINVOICE_READY = 'ready';

    public const EINVOICE_SUBMITTED = 'submitted';

    public const EINVOICE_CLEARED = 'cleared';

    public const EINVOICE_FAILED = 'failed';

    protected $fillable = [
        'business_id',
        'customer_id',
        'template_id',
        'document_type',
        'invoice_number',
        'public_token',
        'issue_date',
        'due_date',
        'subtotal_kobo',
        'discount_type',
        'discount_value',
        'discount_kobo',
        'early_discount_enabled',
        'early_discount_rate',
        'early_discount_days',
        'early_discount_deadline',
        'early_discount_kobo',
        'early_discount_applied_at',
        'late_fee_enabled',
        'late_fee_type',
        'late_fee_value',
        'late_fee_fixed_kobo',
        'late_fee_grace_days',
        'late_fee_max_kobo',
        'late_fee_kobo',
        'late_fee_applied_at',
        'taxable_subtotal_kobo',
        'non_taxable_subtotal_kobo',
        'zero_rated_subtotal_kobo',
        'exempt_subtotal_kobo',
        'vat_rate',
        'vat_kobo',
        'wht_rate',
        'wht_category',
        'wht_kobo',
        'wht_credit_note_number',
        'wht_credit_note_received_at',
        'lpo_number',
        'internal_approval_ref',
        'total_kobo',
        'net_payable_kobo',
        'paid_kobo',
        'credit_note_total_kobo',
        'view_count',
        'last_viewed_at',
        'status',
        'approval_status',
        'approved_by',
        'approved_at',
        'accepted_signature_name',
        'accepted_signature_title',
        'accepted_ip',
        'accepted_at',
        'counter_offer_notes',
        'counter_offer_status',
        'counter_offer_at',
        'rejected_reason',
        'rejected_at',
        'source_quote_id',
        'recurring_invoice_id',
        'billing_period_key',
        'converted_invoice_id',
        'converted_at',
        'is_disputed',
        'chaser_paused',
        'promised_pay_date',
        'promised_pay_note',
        'promised_pay_recorded_at',
        'promise_broken_notified_at',
        'chaser_channels',
        'dispute_reason',
        'credit_limit_exceeded',
        'credit_exposure_at_creation_kobo',
        'credit_limit_at_creation_kobo',
        'credit_override_used',
        'credit_override_by',
        'credit_override_at',
        'credit_override_reason',
        'credit_approval_status',
        'credit_approved_by',
        'credit_approved_at',
        'credit_rejected_reason',
        'notes',
        'payment_instructions',
        'einvoice_status',
        'einvoice_irn',
        'einvoice_csid',
        'einvoice_submitted_at',
        'einvoice_payload',
        'einvoice_last_error',
        'sent_at',
        'scheduled_send_at',
        'paid_at',
    ];

    protected $appends = [
        'balance_kobo',
        'effective_payable_kobo',
        'early_discount_potential_kobo',
        'early_discount_eligible',
        'days_overdue',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'early_discount_deadline' => 'date:Y-m-d',
            'subtotal_kobo' => 'integer',
            'discount_value' => 'float',
            'discount_kobo' => 'integer',
            'early_discount_enabled' => 'boolean',
            'chaser_paused' => 'boolean',
            'promised_pay_date' => 'date:Y-m-d',
            'promised_pay_recorded_at' => 'datetime',
            'promise_broken_notified_at' => 'datetime',
            'chaser_channels' => 'array',
            'scheduled_send_at' => 'datetime',
            'accepted_at' => 'datetime',
            'counter_offer_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'view_count' => 'integer',
            'credit_note_total_kobo' => 'integer',
            'early_discount_rate' => 'float',
            'early_discount_days' => 'integer',
            'early_discount_kobo' => 'integer',
            'early_discount_applied_at' => 'datetime',
            'late_fee_enabled' => 'boolean',
            'late_fee_value' => 'float',
            'late_fee_fixed_kobo' => 'integer',
            'late_fee_grace_days' => 'integer',
            'late_fee_max_kobo' => 'integer',
            'late_fee_kobo' => 'integer',
            'late_fee_applied_at' => 'datetime',
            'taxable_subtotal_kobo' => 'integer',
            'non_taxable_subtotal_kobo' => 'integer',
            'zero_rated_subtotal_kobo' => 'integer',
            'exempt_subtotal_kobo' => 'integer',
            'vat_rate' => 'float',
            'vat_kobo' => 'integer',
            'wht_rate' => 'float',
            'wht_kobo' => 'integer',
            'total_kobo' => 'integer',
            'net_payable_kobo' => 'integer',
            'paid_kobo' => 'integer',
            'sent_at' => 'datetime',
            'paid_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'converted_at' => 'datetime',
            'einvoice_submitted_at' => 'datetime',
            'einvoice_payload' => 'array',
            'is_disputed' => 'boolean',
            'credit_limit_exceeded' => 'boolean',
            'credit_exposure_at_creation_kobo' => 'integer',
            'credit_limit_at_creation_kobo' => 'integer',
            'credit_override_used' => 'boolean',
            'credit_override_at' => 'datetime',
            'credit_approved_at' => 'datetime',
            'wht_credit_note_received_at' => 'datetime',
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

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creditOverrider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_override_by');
    }

    public function creditApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_approved_by');
    }

    public function sourceQuote(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_quote_id');
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class, 'recurring_invoice_id');
    }

    public function convertedInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'converted_invoice_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    public function chaserLogs(): HasMany
    {
        return $this->hasMany(ChaserLog::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(InvoiceMilestone::class)->orderBy('sort_order');
    }

    public function views(): HasMany
    {
        return $this->hasMany(InvoiceView::class)->latest('viewed_at');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class)->latest('issued_at');
    }

    public function getEffectivePayableKoboAttribute(): int
    {
        return max(
            0,
            (int) $this->net_payable_kobo
            - (int) $this->early_discount_kobo
            + (int) $this->late_fee_kobo
            - (int) $this->credit_note_total_kobo
        );
    }

    public function getEarlyDiscountEligibleAttribute(): bool
    {
        if (! $this->early_discount_enabled || (float) $this->early_discount_rate <= 0 || ! $this->early_discount_deadline) {
            return false;
        }
        if ((int) $this->late_fee_kobo > 0 || in_array($this->status, [self::STATUS_PAID, self::STATUS_VOID], true)) {
            return false;
        }

        return now()->startOfDay()->lte($this->early_discount_deadline);
    }

    public function getEarlyDiscountPotentialKoboAttribute(): int
    {
        if (! $this->early_discount_enabled || (float) $this->early_discount_rate <= 0) {
            return 0;
        }

        return Money::percentOf((int) $this->net_payable_kobo, $this->early_discount_rate);
    }

    public function getBalanceKoboAttribute(): int
    {
        return max(0, $this->effective_payable_kobo - (int) $this->paid_kobo);
    }

    public function getDaysOverdueAttribute(): int
    {
        if (! $this->due_date || in_array($this->status, [self::STATUS_PAID, self::STATUS_VOID, self::STATUS_DRAFT], true)) {
            return 0;
        }

        $diff = (int) $this->due_date->diffInDays(now()->startOfDay(), false);

        return max(0, $diff);
    }

    /**
     * Allow both public UUID and numeric ID route binding (ownership is enforced in controllers).
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $column = $field ?? $this->getRouteKeyName();
        $raw = (string) $value;

        if ($column === 'uuid') {
            if (Str::isUuid($raw) || Str::isUlid($raw)) {
                return $this->where('uuid', $raw)->first();
            }
            if (ctype_digit($raw)) {
                return $this->where('id', (int) $raw)->first();
            }

            return null;
        }

        return $this->where($column, $raw)->first();
    }
}
