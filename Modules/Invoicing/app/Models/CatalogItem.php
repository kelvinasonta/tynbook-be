<?php

namespace Modules\Invoicing\Models;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CatalogItem extends Model
{
    use HasFactory, HasPublicUuid, SoftDeletes;

    public const TYPE_PRODUCT = 'product';
    public const TYPE_SERVICE = 'service';

    protected $fillable = [
        'business_id',
        'type',
        'name',
        'sku',
        'description',
        'unit',
        'unit_price_kobo',
        'default_tax_rate',
        'tax_treatment',
        'hsn_sac_code',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit_price_kobo' => 'integer',
            'default_tax_rate' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
