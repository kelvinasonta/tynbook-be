<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryUomConversion extends TenantModel
{
    protected $table = 'inventory_uom_conversions';

    protected $fillable = [
        'inventory_item_id',
        'from_uom_id',
        'to_uom_id',
        'multiplier',
    ];

    protected function casts(): array
    {
        return [
            'multiplier' => 'float',
        ];
    }

    public function fromUom(): BelongsTo
    {
        return $this->belongsTo(InventoryUom::class, 'from_uom_id');
    }

    public function toUom(): BelongsTo
    {
        return $this->belongsTo(InventoryUom::class, 'to_uom_id');
    }
}
