<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Workspace\Models\Business;

class WhatsAppPhoneRoute extends Model
{
    protected $table = 'whatsapp_phone_routes';

    protected $fillable = [
        'phone_number_id',
        'business_id',
        'is_platform_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_platform_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }
}
