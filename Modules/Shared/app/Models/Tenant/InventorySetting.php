<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class InventorySetting extends TenantModel
{
    protected $table = 'inventory_settings';

    protected $fillable = [
        'default_costing_method',
        'oversell_policy',
        'require_po_approval',
        'auto_reserve_on_order_confirm',
    ];

    protected function casts(): array
    {
        return [
            'require_po_approval' => 'boolean',
            'auto_reserve_on_order_confirm' => 'boolean',
        ];
    }
}
