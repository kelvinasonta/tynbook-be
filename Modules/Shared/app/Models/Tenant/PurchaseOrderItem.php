<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends TenantModel
{
    protected $table = 'purchase_order_items';

    protected $fillable = [
        'purchase_order_id',
        'line_type',
        'inventory_item_id',
        'description',
        'quantity_ordered',
        'quantity_received',
        'unit_cost_kobo',
        'line_total_kobo',
        'weight_grams',
    ];

    protected function casts(): array
    {
        return [
            'quantity_ordered' => 'float',
            'quantity_received' => 'float',
            'unit_cost_kobo' => 'integer',
            'line_total_kobo' => 'integer',
            'weight_grams' => 'integer',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
