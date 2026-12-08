<?php

namespace Modules\Workspace\Services;

use Modules\Shared\Services\PermissionCatalog;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Auth\Models\User;

class RoleService
{
    public function ensureDefaultRoles(Business $business): void
    {
        $existingSlugs = $business->roles()->pluck('slug')->all();

        foreach (PermissionCatalog::defaultRoles() as $def) {
            if (in_array($def['slug'], $existingSlugs, true)) {
                continue;
            }

            $business->roles()->create([
                'name' => $def['name'],
                'slug' => $def['slug'],
                'description' => $def['description'],
                'permissions' => $def['permissions'],
                'is_system' => $def['is_system'],
            ]);
        }
    }

    public function resolveRole(Business $business, string $slug): ?Role
    {
        $this->ensureDefaultRoles($business);

        return $business->roles()->where('slug', $slug)->first();
    }

    /**
     * @return array{grant: list<string>, revoke: list<string>}
     */
    public function decodeOverrides(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return ['grant' => [], 'revoke' => []];
        }

        $grant = array_values(array_filter(
            array_map('strval', (array) ($raw['grant'] ?? [])),
            fn (string $key) => PermissionCatalog::isValidKey($key)
        ));
        $revoke = array_values(array_filter(
            array_map('strval', (array) ($raw['revoke'] ?? [])),
            fn (string $key) => PermissionCatalog::isValidKey($key)
        ));

        return [
            'grant' => array_values(array_unique($grant)),
            'revoke' => array_values(array_unique($revoke)),
        ];
    }

    /**
     * @return list<string>
     */
    public function effectivePermissions(Business $business, User $user): array
    {
        if ($business->owner_id === $user->id) {
            return PermissionCatalog::allKeys();
        }

        $membership = $user->membershipFor($business->id);
        if (! $membership) {
            return [];
        }

        if (($membership->pivot?->status ?? 'active') === 'suspended') {
            return [];
        }

        $roleModel = null;
        if ($membership->pivot?->role_id) {
            $roleModel = $business->roles()->where('id', $membership->pivot->role_id)->first();
        }
        if (! $roleModel && $membership->pivot?->role) {
            $roleModel = $this->resolveRole($business, (string) $membership->pivot->role);
        }

        $base = is_array($roleModel?->permissions) ? $roleModel->permissions : [];
        $overrides = $this->decodeOverrides($membership->pivot?->permission_overrides);

        $merged = array_unique(array_merge($base, $overrides['grant']));
        $effective = array_values(array_diff($merged, $overrides['revoke']));

        return array_values(array_filter($effective, fn (string $k) => PermissionCatalog::isValidKey($k)));
    }

    public function hasPermission(Business $business, User $user, string $permission): bool
    {
        return in_array($permission, $this->effectivePermissions($business, $user), true);
    }

    /**
     * @param  list<string>  $permissions
     */
    public function hasAnyPermission(Business $business, User $user, array $permissions): bool
    {
        $effective = $this->effectivePermissions($business, $user);

        foreach ($permissions as $permission) {
            if (in_array($permission, $effective, true)) {
                return true;
            }
        }

        return false;
    }
}
