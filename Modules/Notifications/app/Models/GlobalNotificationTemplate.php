<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class GlobalNotificationTemplate extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'channel',
        'event_key',
        'subject',
        'body',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
