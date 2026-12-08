<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class VirtualAccount extends TenantModel
{
    protected $table = 'virtual_accounts';

    protected $fillable = [
        'customer_id',
        'account_name',
        'account_number',
        'bank_name',
        'provider',
        'provider_reference',
        'currency',
        'status',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
        ];
    }
}
