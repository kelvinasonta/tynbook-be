<?php

namespace Modules\Operations\Models;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends TenantModel
{
    use SoftDeletes;

    protected $table = 'departments';

    protected $fillable = [
        'name',
        'code',
        'manager_id',
        'description',
    ];
}
