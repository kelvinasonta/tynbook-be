<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowLog extends TenantModel
{
    protected $table = 'workflow_logs';

    protected $fillable = [
        'workflow_rule_id',
        'trigger_event',
        'subject_type',
        'subject_id',
        'status',
        'summary',
        'payload',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'executed_at' => 'datetime',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(WorkflowRule::class, 'workflow_rule_id');
    }
}
