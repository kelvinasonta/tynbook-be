<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\RoleService;

class UpdateRoleAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, Role $role, User $actor, array $validated, ?string $ip): Role
    {
        if ($role->slug === 'owner' || $role->is_system) {
            abort(403, 'System roles cannot be modified directly. Create a custom role instead.');
        }

        $permissions = array_values(array_unique($validated['permissions']));
        foreach ($permissions as $perm) {
            if (! PermissionCatalog::isValidKey($perm)) {
                abort(422, "Invalid permission key: {$perm}");
            }
        }

        if ($business->owner_id !== $actor->id) {
            $actorPermissions = $this->roleService->effectivePermissions($business, $actor);
            if (array_diff($permissions, $actorPermissions) !== []) {
                abort(403, 'You cannot assign permissions that you do not hold yourself.');
            }
        }

        $role->update([
            'name' => $validated['name'] ?? $role->name,
            'description' => array_key_exists('description', $validated) ? $validated['description'] : $role->description,
            'permissions' => $permissions,
        ]);

        $this->audit->log($business, $actor, 'role.updated', $role, [
            'role_slug' => $role->slug,
            'permissions' => $permissions,
        ], $ip);

        return $role->fresh();
    }
}
