<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends TenantModel
{
    use SoftDeletes;

    protected $table = 'projects';

    protected $fillable = [
        'name',
        'code',
        'customer_id',
        'department_id',
        'owner_id',
        'status',
        'budget_kobo',
        'start_date',
        'due_date',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'budget_kobo' => 'integer',
            'start_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
        ];
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'project_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class, 'project_id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class, 'project_id');
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(ProjectTimeLog::class, 'project_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ProjectComment::class, 'project_id');
    }
}
