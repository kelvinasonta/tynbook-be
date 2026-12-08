<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class CrmActivity extends TenantModel
{
    protected $table = 'crm_activities';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'activity_type',
        'subject',
        'body',
        'due_at',
        'completed_at',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'entity_id' => 'integer',
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
