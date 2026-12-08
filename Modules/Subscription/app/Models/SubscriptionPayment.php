<?php

namespace Modules\Subscription\Models;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;

use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionPayment extends Model
{
    use HasFactory, HasPublicUuid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'business_id',
        'user_id',
        'plan',
        'billing_period',
        'amount_kobo',
        'reference',
        'invoice_code',
        'provider',
        'status',
        'failure_reason',
        'authorization_url',
        'paid_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'paid_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
