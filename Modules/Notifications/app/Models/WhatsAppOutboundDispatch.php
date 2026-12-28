<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;

class WhatsAppOutboundDispatch extends Model
{
    use HasPublicUuid;

    protected $table = 'whatsapp_outbound_dispatches';

    protected $fillable = [
        'uuid',
        'wamid',
        'business_id',
        'phone_number_id',
        'recipient_phone',
        'dispatch_type',
        'related_type',
        'related_id',
        'chaser_log_id',
        'meta_status',
        'failed_code',
        'failed_reason',
        'sent_at',
        'delivered_at',
        'read_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }
}
