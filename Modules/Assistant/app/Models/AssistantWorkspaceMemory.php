<?php

namespace Modules\Assistant\Models;

use Modules\Shared\Models\Tenant\TenantModel;

class AssistantWorkspaceMemory extends TenantModel
{
    protected $table = 'assistant_workspace_memories';

    protected $fillable = [
        'key',
        'category',
        'value',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
