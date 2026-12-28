<?php

namespace Modules\Workspace\Models;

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
        'solo_fallback_enabled',
        'min_approvers_for_dual_control',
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
            'solo_fallback_enabled' => 'boolean',
            'min_approvers_for_dual_control' => 'integer',
            'stages' => 'array',
        ];
    }
}
