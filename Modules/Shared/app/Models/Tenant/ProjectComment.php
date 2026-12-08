<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectComment extends TenantModel
{
    protected $table = 'project_comments';

    protected $fillable = [
        'project_id',
        'user_id',
        'body',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
