<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCountItem extends TenantModel
{
    protected $table = 'stock_count_items';

    protected $fillable = [
        'stock_count_id',
        'inventory_item_id',
        'system_quantity',
        'counted_quantity',
        'variance',
        'unit_cost_kobo',
        'reason_code',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'system_quantity' => 'float',
            'counted_quantity' => 'float',
            'variance' => 'float',
            'unit_cost_kobo' => 'integer',
        ];
    }

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
