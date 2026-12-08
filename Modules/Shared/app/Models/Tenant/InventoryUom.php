<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class InventoryUom extends TenantModel
{
    protected $table = 'inventory_uoms';

    protected $fillable = [
        'code',
        'name',
    ];
}
