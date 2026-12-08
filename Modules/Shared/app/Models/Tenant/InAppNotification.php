<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class InAppNotification extends TenantModel
{
    protected $table = 'in_app_notifications';

    protected $fillable = [
        'user_id',
        'actor_id',
        'type',
        'title',
        'body',
        'severity',
        'action_url',
        'entity_type',
        'entity_id',
        'metadata',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'actor_id' => 'integer',
            'entity_id' => 'integer',
            'metadata' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
