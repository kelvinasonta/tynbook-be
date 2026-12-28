<?php

namespace Modules\Notifications\Models;

use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Receipt;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChaserLog extends Model
{
    use HasFactory, HasPublicUuid;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_LOGGED = 'logged';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'business_id',
        'invoice_id',
        'customer_id',
        'chaser_rule_id',
        'receipt_id',
        'channel',
        'event_type',
        'idempotency_key',
        'recipient',
        'message_preview',
        'status',
        'delivery_status',
        'provider',
        'provider_message_id',
        'wamid',
        'fallback_parent_log_id',
        'is_consolidated_bundle',
        'bundle_invoice_ids',
        'error_message',
        'metadata',
        'attempts',
        'sent_at',
        'delivered_at',
        'read_at',
        'next_retry_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'metadata' => 'array',
            'is_consolidated_bundle' => 'boolean',
            'bundle_invoice_ids' => 'array',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'next_retry_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ChaserRule::class, 'chaser_rule_id');
    }
}
