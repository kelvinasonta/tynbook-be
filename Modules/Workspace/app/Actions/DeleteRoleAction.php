<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteRoleAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, Role $role, User $actor, ?string $ip): void
    {
        if ($role->is_system) {
            abort(422, 'Default system roles cannot be deleted.');
        }

        $inUseByMembers = $business->users()->wherePivot('role', $role->slug)->exists();
        $inUseByInvites = $business->invitations()
            ->where('status', TeamInvitation::STATUS_PENDING)
            ->where('role', $role->slug)
            ->exists();

        if ($inUseByMembers || $inUseByInvites) {
            abort(422, 'Reassign members and pending invitations using this role before deleting it.');
        }

        $slug = $role->slug;
        $role->delete();

        $this->audit->log($business, $actor, 'role.deleted', null, [
            'role_slug' => $slug,
        ], $ip);
    }
}
