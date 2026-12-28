<?php

namespace Modules\Invoicing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;

class InvoiceMilestone extends Model
{
    use HasPublicUuid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    protected $fillable = [
        'business_id',
        'invoice_id',
        'sort_order',
        'title',
        'percentage',
        'amount_kobo',
        'paid_kobo',
        'due_date',
        'status',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'percentage' => 'float',
            'amount_kobo' => 'integer',
            'paid_kobo' => 'integer',
            'due_date' => 'date',
            'paid_at' => 'datetime',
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
}
