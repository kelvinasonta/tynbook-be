<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\RoleService;
use Modules\Workspace\Services\TeamService;

class UpdateMemberRoleAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<int, string>
     */
    public function execute(Business $business, User $actor, User $target, string $roleInput, ?string $ip): array
    {
        $this->roleService->ensureDefaultRoles($business);

        if ($target->id === $business->owner_id) {
            abort(403, 'Cannot change the business owner role.');
        }

        if ($target->id === $actor->id && $business->owner_id !== $actor->id) {
            abort(403, 'You cannot modify your own role.');
        }

        abort_if(! $business->users()->where('users.id', $target->id)->exists(), 404, 'Member not found.');
        $this->teamService->guardMemberHierarchy($actor, $target, $business);

        if (strtolower(trim($roleInput)) === 'owner') {
            abort(403, 'Cannot escalate a member to Owner.');
        }

        $roleModel = $this->roleService->resolveRole($business, $roleInput);
        if (! $roleModel || $roleModel->slug === 'owner') {
            abort($roleModel ? 403 : 422, 'Selected role does not exist or cannot be assigned.');
        }

        $this->teamService->guardRoleEscalation($actor, $business, $roleModel);

        $oldRole = $target->roleInBusiness($business);

        $business->users()->updateExistingPivot($target->id, [
            'role' => $roleModel->slug,
            'role_id' => $roleModel->id,
        ]);

        $this->audit->log($business, $actor, 'team.role_updated', $target, [
            'email' => $target->email,
            'role' => $roleModel->slug,
            'changes' => [
                'role' => ['from' => $oldRole, 'to' => $roleModel->slug],
            ],
        ], $ip);

        if ($oldRole !== $roleModel->slug) {
            \Modules\Workspace\Events\TeamMemberUpdatedEvent::dispatch(
                $business,
                $actor,
                $target,
                "Role changed from {$oldRole} to {$roleModel->name}",
            );
        }

        return $this->roleService->effectivePermissions($business, $target);
    }
}
