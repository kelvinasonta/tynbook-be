<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppWebhookEvent extends Model
{
    protected $table = 'whatsapp_webhook_events';

    public $timestamps = false;

    protected $fillable = [
        'wamid',
        'event_type',
        'phone_number_id',
        'payload_hash',
        'status',
        'error_message',
        'processed_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
