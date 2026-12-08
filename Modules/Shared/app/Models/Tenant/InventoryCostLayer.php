<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryCostLayer extends TenantModel
{
    protected $table = 'inventory_cost_layers';

    protected $fillable = [
        'inventory_item_id',
        'warehouse_id',
        'source_type',
        'source_id',
        'quantity_initial',
        'quantity_remaining',
        'unit_cost_kobo',
        'landed_cost_per_unit_kobo',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_initial' => 'float',
            'quantity_remaining' => 'float',
            'unit_cost_kobo' => 'integer',
            'landed_cost_per_unit_kobo' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }
}
