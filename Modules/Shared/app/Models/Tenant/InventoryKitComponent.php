<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryKitComponent extends TenantModel
{
    protected $table = 'inventory_kit_components';

    protected $fillable = [
        'kit_item_id',
        'component_item_id',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
        ];
    }

    public function kit(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'kit_item_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'component_item_id');
    }
}
