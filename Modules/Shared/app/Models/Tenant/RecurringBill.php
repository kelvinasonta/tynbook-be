<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Modules\Shared\Models\Concerns\HasPublicUuid;

class RecurringBill extends TenantModel
{
    use HasPublicUuid;

    protected $table = 'recurring_bills';

    protected $fillable = [
        'title',
        'category',
        'vendor_name',
        'amount_kobo',
        'tax_kobo',
        'wht_kobo',
        'wht_rate_bps',
        'frequency',
        'next_run_date',
        'last_run_at',
        'is_active',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'tax_kobo' => 'integer',
            'wht_kobo' => 'integer',
            'wht_rate_bps' => 'integer',
            'next_run_date' => 'date:Y-m-d',
            'last_run_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
