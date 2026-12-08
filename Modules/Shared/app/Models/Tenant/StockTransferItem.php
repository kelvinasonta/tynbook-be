<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransferItem extends TenantModel
{
    protected $table = 'stock_transfer_items';

    protected $fillable = [
        'stock_transfer_id',
        'inventory_item_id',
        'quantity_requested',
        'quantity_dispatched',
        'quantity_received',
        'unit_cost_kobo',
        'lot_number',
    ];

    protected function casts(): array
    {
        return [
            'quantity_requested' => 'float',
            'quantity_dispatched' => 'float',
            'quantity_received' => 'float',
            'unit_cost_kobo' => 'integer',
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
