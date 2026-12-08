<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkflowRule extends TenantModel
{
    use SoftDeletes;

    protected $table = 'workflow_rules';

    protected $fillable = [
        'name',
        'trigger_event',
        'conditions',
        'actions',
        'is_active',
        'executions_count',
        'last_triggered_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'actions' => 'array',
            'is_active' => 'boolean',
            'executions_count' => 'integer',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WorkflowLog::class, 'workflow_rule_id');
    }
}
