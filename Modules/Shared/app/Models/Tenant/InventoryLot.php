<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryLot extends TenantModel
{
    protected $table = 'inventory_lots';

    protected $fillable = [
        'inventory_item_id',
        'warehouse_id',
        'bin_id',
        'lot_number',
        'quantity_on_hand',
        'quantity_committed',
        'manufactured_at',
        'expires_at',
        'unit_cost_kobo',
    ];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'float',
            'quantity_committed' => 'float',
            'manufactured_at' => 'date:Y-m-d',
            'expires_at' => 'date:Y-m-d',
            'unit_cost_kobo' => 'integer',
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
