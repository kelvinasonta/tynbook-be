<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectTimeLog extends TenantModel
{
    protected $table = 'project_time_logs';

    protected $fillable = [
        'project_id',
        'task_id',
        'user_id',
        'hours',
        'logged_date',
        'is_billable',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'hours' => 'float',
            'logged_date' => 'date:Y-m-d',
            'is_billable' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }
}
