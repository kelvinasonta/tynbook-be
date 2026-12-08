<?php

namespace Modules\Payments\Models;

use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends Model
{
    use HasFactory, HasPublicUuid;

    protected $fillable = [
        'business_id',
        'payment_id',
        'invoice_id',
        'customer_id',
        'template_id',
        'receipt_number',
        'public_token',
        'amount_paid_kobo',
        'invoice_total_kobo',
        'invoice_paid_to_date_kobo',
        'outstanding_balance_kobo',
        'payment_method',
        'payment_reference',
        'payer_name',
        'paid_at',
        'issued_at',
        'email_sent_at',
        'whatsapp_sent_at',
        'sms_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_paid_kobo' => 'integer',
            'invoice_total_kobo' => 'integer',
            'invoice_paid_to_date_kobo' => 'integer',
            'outstanding_balance_kobo' => 'integer',
            'paid_at' => 'datetime',
            'issued_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'whatsapp_sent_at' => 'datetime',
            'sms_sent_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }
}
