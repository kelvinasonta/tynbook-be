<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseBin extends TenantModel
{
    protected $table = 'warehouse_bins';

    protected $fillable = [
        'warehouse_id',
        'code',
        'name',
        'aisle',
        'rack',
        'shelf',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }
}
