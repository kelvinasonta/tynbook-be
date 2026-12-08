<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class Lead extends TenantModel
{
    use SoftDeletes;

    protected $table = 'leads';

    protected $fillable = [
        'name',
        'company_name',
        'email',
        'phone',
        'source',
        'stage',
        'estimated_value_kobo',
        'assigned_to',
        'follow_up_at',
        'tags',
        'converted_customer_id',
        'converted_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'estimated_value_kobo' => 'integer',
            'tags' => 'array',
            'follow_up_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }
}
