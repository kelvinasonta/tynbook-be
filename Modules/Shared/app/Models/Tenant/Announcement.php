<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends TenantModel
{
    use SoftDeletes;

    protected $table = 'announcements';

    protected $fillable = [
        'title',
        'body',
        'pinned',
        'author_id',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'pinned' => 'boolean',
            'published_at' => 'datetime',
        ];
    }
}
