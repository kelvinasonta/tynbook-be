<?php

namespace Modules\Workspace\Models;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalStep extends TenantModel
{
    protected $table = 'approval_steps';

    protected $fillable = [
        'approval_request_id',
        'step_order',
        'label',
        'required_role_slug',
        'required_role_slugs',
        'required_permission',
        'required_user_id',
        'status',
        'acted_by',
        'solo_fallback_used',
        'decision_note',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'required_role_slugs' => 'array',
            'required_user_id' => 'integer',
            'acted_by' => 'integer',
            'solo_fallback_used' => 'boolean',
            'acted_at' => 'datetime',
        ];
    }

    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }
}
