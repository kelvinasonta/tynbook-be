<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends TenantModel
{
    protected $table = 'stock_movements';

    protected $fillable = [
        'inventory_item_id',
        'warehouse_id',
        'bin_id',
        'lot_id',
        'movement_type',
        'quantity_delta',
        'balance_after',
        'unit_cost_kobo',
        'total_cost_kobo',
        'reference_type',
        'reference_id',
        'reason',
        'reason_code',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'float',
            'balance_after' => 'float',
            'unit_cost_kobo' => 'integer',
            'total_cost_kobo' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
