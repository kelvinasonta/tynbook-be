<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryNoteItem extends TenantModel
{
    protected $table = 'delivery_note_items';

    protected $fillable = [
        'delivery_note_id',
        'inventory_item_id',
        'quantity',
        'cogs_kobo',
        'lot_id',
        'serial_numbers',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'cogs_kobo' => 'integer',
            'serial_numbers' => 'array',
        ];
    }

    public function deliveryNote(): BelongsTo
    {
        return $this->belongsTo(DeliveryNote::class, 'delivery_note_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
