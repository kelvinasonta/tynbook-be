<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class Deal extends TenantModel
{
    use SoftDeletes;

    protected $table = 'deals';

    protected $fillable = [
        'title',
        'customer_id',
        'lead_id',
        'stage',
        'value_kobo',
        'probability',
        'expected_close_date',
        'owner_id',
        'closed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'value_kobo' => 'integer',
            'probability' => 'integer',
            'expected_close_date' => 'date:Y-m-d',
            'closed_at' => 'datetime',
        ];
    }
}
