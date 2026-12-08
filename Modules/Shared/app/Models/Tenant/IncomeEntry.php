<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class IncomeEntry extends TenantModel
{
    protected $table = 'income_entries';

    protected $fillable = [
        'reference',
        'title',
        'source',
        'customer_id',
        'invoice_id',
        'amount_kobo',
        'received_date',
        'payment_method',
        'status',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'received_date' => 'date:Y-m-d',
        ];
    }
}
