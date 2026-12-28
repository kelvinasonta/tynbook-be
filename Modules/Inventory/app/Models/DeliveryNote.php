<?php

namespace Modules\Inventory\Models;

use Modules\Crm\Models\SalesOrder;
use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryNote extends TenantModel
{
    protected $table = 'delivery_notes';

    protected $fillable = [
        'delivery_number',
        'sales_order_id',
        'invoice_id',
        'warehouse_id',
        'status',
        'picked_at',
        'packed_at',
        'shipped_at',
        'delivered_at',
        'carrier',
        'tracking_number',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'picked_at' => 'datetime',
            'packed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class, 'delivery_note_id');
    }
}
