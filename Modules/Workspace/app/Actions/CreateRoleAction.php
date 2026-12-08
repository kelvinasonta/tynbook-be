<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\RoleService;
use Illuminate\Support\Str;

class CreateRoleAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): Role
    {
        $this->roleService->ensureDefaultRoles($business);

        $slug = Str::slug($validated['name']);
        if ($slug === '' || $slug === 'owner') {
            abort(422, 'This role name is reserved.');
        }

        if ($business->roles()->where('slug', $slug)->exists()) {
            abort(422, 'A role with this name already exists.');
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
                abort(403, 'You cannot grant permissions that you do not hold yourself.');
            }
        }

        $role = $business->roles()->create([
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'permissions' => $permissions,
            'is_system' => false,
        ]);

        $this->audit->log($business, $actor, 'role.created', $role, [
            'role_slug' => $role->slug,
            'permissions_count' => count($permissions),
        ], $ip);

        return $role;
    }
}
