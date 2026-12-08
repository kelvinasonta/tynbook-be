<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventorySerial extends TenantModel
{
    protected $table = 'inventory_serials';

    protected $fillable = [
        'inventory_item_id',
        'warehouse_id',
        'lot_id',
        'serial_number',
        'status',
        'unit_cost_kobo',
        'reference_type',
        'reference_id',
    ];

    protected function casts(): array
    {
        return [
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
