<?php

namespace Modules\Invoicing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_id',
        'catalog_item_id',
        'description',
        'quantity',
        'unit_price_kobo',
        'tax_treatment',
        'hsn_sac_code',
        'discount_kobo',
        'line_total_kobo',
        'vat_kobo',
        'vat_rate',
        'is_optional',
        'is_selected',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price_kobo' => 'integer',
            'discount_kobo' => 'integer',
            'line_total_kobo' => 'integer',
            'vat_kobo' => 'integer',
            'vat_rate' => 'float',
            'is_optional' => 'boolean',
            'is_selected' => 'boolean',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }
}
