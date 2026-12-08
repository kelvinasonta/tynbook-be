<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends TenantModel
{
    protected $table = 'sales_return_items';

    protected $fillable = [
        'sales_return_id',
        'inventory_item_id',
        'quantity',
        'disposition',
        'unit_cost_kobo',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_cost_kobo' => 'integer',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
