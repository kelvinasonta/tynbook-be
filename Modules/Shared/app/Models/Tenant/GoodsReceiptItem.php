<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptItem extends TenantModel
{
    protected $table = 'goods_receipt_items';

    protected $fillable = [
        'goods_receipt_id',
        'purchase_order_item_id',
        'inventory_item_id',
        'quantity_received',
        'unit_cost_kobo',
        'landed_cost_allocated_kobo',
        'lot_number',
        'expires_at',
        'serial_numbers',
    ];

    protected function casts(): array
    {
        return [
            'quantity_received' => 'float',
            'unit_cost_kobo' => 'integer',
            'landed_cost_allocated_kobo' => 'integer',
            'expires_at' => 'date:Y-m-d',
            'serial_numbers' => 'array',
        ];
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
