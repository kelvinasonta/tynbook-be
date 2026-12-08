<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrder extends TenantModel
{
    protected $table = 'sales_orders';

    protected $fillable = [
        'order_number',
        'customer_id',
        'quote_id',
        'invoice_id',
        'order_date',
        'expected_delivery_date',
        'status',
        'subtotal_kobo',
        'discount_kobo',
        'vat_rate',
        'vat_kobo',
        'total_kobo',
        'warehouse_id',
        'stock_deducted',
        'stock_reserved',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'expected_delivery_date' => 'date:Y-m-d',
            'subtotal_kobo' => 'integer',
            'discount_kobo' => 'integer',
            'vat_rate' => 'float',
            'vat_kobo' => 'integer',
            'total_kobo' => 'integer',
            'stock_deducted' => 'boolean',
            'stock_reserved' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'sales_order_id');
    }
}
