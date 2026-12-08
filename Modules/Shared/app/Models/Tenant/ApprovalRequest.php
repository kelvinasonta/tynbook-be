<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalRequest extends TenantModel
{
    protected $table = 'approval_requests';

    protected $fillable = [
        'policy_id',
        'action_key',
        'subject_type',
        'subject_id',
        'title',
        'description',
        'amount_kobo',
        'status',
        'current_step_order',
        'total_steps',
        'requested_by',
        'reviewer_id',
        'decision_note',
        'reviewed_at',
        'approved_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'policy_id' => 'integer',
            'amount_kobo' => 'integer',
            'current_step_order' => 'integer',
            'total_steps' => 'integer',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class, 'approval_request_id')->orderBy('step_order');
    }
}
