<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBalance extends TenantModel
{
    protected $table = 'inventory_balances';

    protected $fillable = [
        'inventory_item_id',
        'warehouse_id',
        'bin_id',
        'quantity_on_hand',
        'quantity_committed',
        'quantity_incoming',
        'reorder_point',
        'safety_stock',
        'average_cost_kobo',
    ];

    protected $appends = ['quantity_available'];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'float',
            'quantity_committed' => 'float',
            'quantity_incoming' => 'float',
            'reorder_point' => 'float',
            'safety_stock' => 'float',
            'average_cost_kobo' => 'integer',
        ];
    }

    public function getQuantityAvailableAttribute(): float
    {
        return round((float) $this->quantity_on_hand - (float) $this->quantity_committed, 2);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function bin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'bin_id');
    }
}
