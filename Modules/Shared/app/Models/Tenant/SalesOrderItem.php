<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderItem extends TenantModel
{
    protected $table = 'sales_order_items';

    protected $fillable = [
        'sales_order_id',
        'catalog_item_id',
        'inventory_item_id',
        'description',
        'quantity',
        'unit_price_kobo',
        'line_total_kobo',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price_kobo' => 'integer',
            'line_total_kobo' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }
}
