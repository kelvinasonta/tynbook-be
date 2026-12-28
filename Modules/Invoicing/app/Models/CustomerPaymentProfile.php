<?php

namespace Modules\Invoicing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;

class CustomerPaymentProfile extends Model
{
    use HasPublicUuid;

    public const TIER_PROMPT = 'prompt';

    public const TIER_STEADY = 'steady';

    public const TIER_SLOW = 'slow';

    public const TIER_HIGH_RISK = 'high_risk';

    protected $table = 'customer_payment_profiles';

    protected $fillable = [
        'uuid',
        'business_id',
        'customer_id',
        'paid_invoices_count',
        'avg_days_to_pay',
        'median_days_to_pay',
        'broken_promises_count',
        'payer_tier',
        'best_channel',
        'best_send_hour',
        'channel_response_stats',
        'last_recalculated_at',
    ];

    protected function casts(): array
    {
        return [
            'paid_invoices_count' => 'integer',
            'avg_days_to_pay' => 'float',
            'median_days_to_pay' => 'float',
            'broken_promises_count' => 'integer',
            'best_send_hour' => 'integer',
            'channel_response_stats' => 'array',
            'last_recalculated_at' => 'datetime',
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
}
