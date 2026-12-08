<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventoryItem extends TenantModel
{
    use SoftDeletes;

    protected $table = 'inventory_items';

    protected $fillable = [
        'warehouse_id',
        'catalog_item_id',
        'sku',
        'barcode',
        'name',
        'category',
        'unit',
        'tracking_mode',
        'costing_method',
        'is_kit',
        'abc_class',
        'weight_grams',
        'preferred_supplier_id',
        'quantity_on_hand',
        'reorder_level',
        'safety_stock',
        'lead_time_days',
        'base_uom_id',
        'unit_cost_kobo',
        'selling_price_kobo',
        'responsible_user_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'float',
            'reorder_level' => 'float',
            'safety_stock' => 'float',
            'lead_time_days' => 'integer',
            'weight_grams' => 'integer',
            'unit_cost_kobo' => 'integer',
            'selling_price_kobo' => 'integer',
            'is_kit' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'inventory_item_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class, 'inventory_item_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(InventoryLot::class, 'inventory_item_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(InventorySerial::class, 'inventory_item_id');
    }

    public function kitComponents(): HasMany
    {
        return $this->hasMany(InventoryKitComponent::class, 'kit_item_id');
    }

    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'preferred_supplier_id');
    }
}
