<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\RoleService;
use Modules\Workspace\Services\TeamService;

class UpdateMemberPermissionsAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{permission_overrides: array{grant: array<int, string>, revoke: array<int, string>}, effective_permissions: array<int, string>}
     */
    public function execute(Business $business, User $actor, User $target, array $validated, ?string $ip): array
    {
        $this->roleService->ensureDefaultRoles($business);

        if ($target->id === $business->owner_id) {
            abort(403, 'Owner permissions cannot be restricted.');
        }

        if ($target->id === $actor->id && $business->owner_id !== $actor->id) {
            abort(403, 'You cannot modify your own permissions.');
        }

        abort_if(! $business->users()->where('users.id', $target->id)->exists(), 404, 'Member not found.');
        $this->teamService->guardMemberHierarchy($actor, $target, $business);

        $grant = array_values(array_unique($validated['grant']));
        $revoke = array_values(array_unique(array_diff($validated['revoke'], $grant)));

        foreach ([...$grant, ...$revoke] as $perm) {
            if (! PermissionCatalog::isValidKey($perm)) {
                abort(422, "Invalid permission key: {$perm}");
            }
        }

        if ($business->owner_id !== $actor->id) {
            $actorPerms = $this->roleService->effectivePermissions($business, $actor);
            if (array_diff($grant, $actorPerms) !== []) {
                abort(403, 'You cannot grant permissions that you do not hold yourself.');
            }
        }

        $pivotRaw = $business->users()->where('users.id', $target->id)->first()?->pivot?->permission_overrides;
        $oldOverrides = is_string($pivotRaw)
            ? (json_decode($pivotRaw, true) ?: ['grant' => [], 'revoke' => []])
            : (is_array($pivotRaw) ? $pivotRaw : ['grant' => [], 'revoke' => []]);

        $overrides = ['grant' => $grant, 'revoke' => $revoke];

        $business->users()->updateExistingPivot($target->id, [
            'permission_overrides' => json_encode($overrides),
        ]);

        $effective = $this->roleService->effectivePermissions($business, $target);

        $this->audit->log($business, $actor, 'team.member_permissions_updated', $target, [
            'email' => $target->email,
            'grant' => $grant,
            'revoke' => $revoke,
            'changes' => [
                'permission_overrides' => ['from' => $oldOverrides, 'to' => $overrides],
            ],
        ], $ip);

        return [
            'permission_overrides' => $overrides,
            'effective_permissions' => $effective,
        ];
    }
}
