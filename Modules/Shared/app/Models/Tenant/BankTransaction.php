<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class BankTransaction extends TenantModel
{
    protected $table = 'bank_transactions';

    protected $fillable = [
        'external_ref',
        'transaction_date',
        'direction',
        'amount_kobo',
        'description',
        'counterparty_name',
        'reconciled_type',
        'reconciled_id',
        'status',
        'reconciled_at',
        'reconciled_by',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'transaction_date' => 'date:Y-m-d',
            'reconciled_at' => 'datetime',
        ];
    }
}
