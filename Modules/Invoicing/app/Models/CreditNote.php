<?php

namespace Modules\Invoicing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;

class CreditNote extends Model
{
    use HasPublicUuid;

    protected $fillable = [
        'business_id',
        'invoice_id',
        'customer_id',
        'issued_by_user_id',
        'credit_note_number',
        'reason',
        'subtotal_kobo',
        'vat_kobo',
        'wht_kobo',
        'total_kobo',
        'issued_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_kobo' => 'integer',
            'vat_kobo' => 'integer',
            'wht_kobo' => 'integer',
            'total_kobo' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }
}
