<?php

namespace Modules\Customers\Models;

use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use HasFactory, HasPublicUuid, SoftDeletes;

    protected $fillable = [
        'business_id',
        'customer_type',
        'name',
        'company_name',
        'email',
        'phone',
        'work_phone',
        'currency',
        'tin',
        'bank_account_number',
        'bank_name',
        'website',
        'department',
        'designation',
        'address',
        'credit_limit_kobo',
        'credit_limit_mode',
        'payment_terms_days',
        'portal_enabled',
        'portal_token',
        'notes',
        'communication_preferences',
        'custom_fields',
    ];

    protected function casts(): array
    {
        return [
            'credit_limit_kobo' => 'integer',
            'payment_terms_days' => 'integer',
            'portal_enabled' => 'boolean',
            'communication_preferences' => 'array',
            'custom_fields' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Normalize Nigerian phone numbers (e.g. 0803... -> 234803...) for WhatsApp links.
     */
    public function whatsappDigits(): string
    {
        $digits = preg_replace('/\D+/', '', $this->phone) ?? '';

        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            return '234' . substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            return '234' . $digits;
        }

        return $digits;
    }
}
