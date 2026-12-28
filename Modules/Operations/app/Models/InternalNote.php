<?php

namespace Modules\Operations\Models;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class InternalNote extends TenantModel
{
    use SoftDeletes;

    protected $table = 'internal_notes';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'body',
        'author_id',
    ];
}
