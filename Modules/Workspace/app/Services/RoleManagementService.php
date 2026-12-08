<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\RoleService;

class RoleManagementService
{
    public function __construct(
        private readonly RoleService $roleService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listRolesWithCounts(Business $business): array
    {
        $this->roleService->ensureDefaultRoles($business);

        $memberCounts = $business->users()
            ->get()
            ->groupBy(fn ($u) => $u->pivot->role)
            ->map->count();

        $roles = $business->roles()
            ->orderByDesc('is_system')
            ->orderBy('id')
            ->get()
            ->map(fn (Role $r) => [
                ...$r->toArray(),
                'members_count' => (int) ($memberCounts[$r->slug] ?? 0),
            ]);

        return [
            'roles' => $roles,
            'catalog' => PermissionCatalog::catalog(),
        ];
    }
}
