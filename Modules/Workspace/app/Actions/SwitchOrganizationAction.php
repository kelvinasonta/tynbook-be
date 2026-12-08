<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\RoleService;

class SwitchOrganizationAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{business: Business, permissions: array<int, string>}
     */
    public function execute(Business $organization, User $user, ?string $ip): array
    {
        $user->forceFill(['active_business_id' => $organization->id])->save();

        $this->audit->log($organization, $user, 'organization.switched', $organization, [
            'organization_id' => $organization->id,
        ], $ip);

        $fresh = $organization->fresh();

        return [
            'business' => $fresh,
            'permissions' => $this->roleService->effectivePermissions($fresh, $user),
        ];
    }
}
