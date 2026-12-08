<?php

namespace Modules\Shared\Models\Tenant;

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
        'required_user_id',
        'status',
        'acted_by',
        'decision_note',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'required_user_id' => 'integer',
            'acted_by' => 'integer',
            'acted_at' => 'datetime',
        ];
    }

    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }
}
