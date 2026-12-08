<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class ApprovalPolicy extends TenantModel
{
    protected $table = 'approval_policies';

    protected $fillable = [
        'action_key',
        'name',
        'description',
        'is_active',
        'min_amount_kobo',
        'require_maker_checker',
        'stages',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'min_amount_kobo' => 'integer',
            'require_maker_checker' => 'boolean',
            'stages' => 'array',
        ];
    }
}
