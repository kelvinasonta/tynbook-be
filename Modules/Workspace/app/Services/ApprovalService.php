<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\ApprovalPolicy;
use Modules\Workspace\Models\ApprovalRequest;
use Modules\Auth\Models\User;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class ApprovalService
{
    public function __construct(
        private readonly ApprovalWorkflowService $workflows,
        private readonly TenantDatabaseManager $tenancy,
        private readonly RoleService $roleService,
        private readonly ModuleManager $modules,
        private readonly FeatureFlagService $features,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listOverview(
        Business $business,
        User $actor,
        ?string $statusFilter,
        ?string $subjectType,
        mixed $subjectId,
    ): array {
        $this->workflows->seedDefaultPolicies($business);
        $this->roleService->ensureDefaultRoles($business);

        $inventoryEnabled = $this->features->isEnabled('inventory')
            && $this->modules->isEnabled($business, 'inventory');

        [$policies, $requests] = $this->tenancy->runForBusiness($business, function () use ($statusFilter, $subjectType, $subjectId, $inventoryEnabled): array {
            $policies = ApprovalPolicy::orderBy('id')
                ->when(! $inventoryEnabled, fn ($q) => $q->where('action_key', '!=', 'purchase_order.issue'))
                ->get();

            $requests = ApprovalRequest::query()
                ->with('steps')
                ->when($statusFilter && $statusFilter !== 'all', fn ($q) => $q->where('status', $statusFilter))
                ->when($subjectType, fn ($q) => $q->where('subject_type', $subjectType))
                ->when($subjectId, fn ($q) => $q->where('subject_id', (int) $subjectId))
                ->when(! $inventoryEnabled, fn ($q) => $q->where('subject_type', '!=', 'purchase_order'))
                ->latest('id')
                ->limit(100)
                ->get();

            return [$policies, $requests];
        });

        $enriched = $this->workflows->enrichRequests($business, $actor, $requests);

        $roles = $business->roles()->orderByDesc('is_system')->orderBy('name')->get(['id', 'name', 'slug', 'is_system']);
        $members = $business->users()
            ->wherePivot('status', 'active')
            ->get(['users.id', 'users.name', 'users.email'])
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => (int) $business->owner_id === (int) $u->id ? 'owner' : $u->pivot->role,
            ])
            ->values();

        if ($business->owner_id && ! $members->contains('id', (int) $business->owner_id)) {
            $ownerUser = User::find($business->owner_id, ['id', 'name', 'email']);
            if ($ownerUser) {
                $members->prepend([
                    'id' => $ownerUser->id,
                    'name' => $ownerUser->name,
                    'email' => $ownerUser->email,
                    'role' => 'owner',
                ]);
            }
        }

        $approvalPermissions = collect(PermissionCatalog::catalog())
            ->flatMap(function (array $group): array {
                return collect($group['permissions'])
                    ->filter(fn (array $p): bool => in_array($p['action'], ['approve', 'manage', 'send'], true))
                    ->map(fn (array $p): array => [
                        'key' => $p['key'],
                        'label' => "{$group['label']}: {$p['label']}",
                    ])
                    ->all();
            })
            ->values()
            ->all();

        $actionCatalog = collect(ApprovalWorkflowService::actionCatalog())
            ->when(! $inventoryEnabled, fn ($c) => $c->reject(fn (array $entry): bool => $entry['action_key'] === 'purchase_order.issue'))
            ->values()
            ->all();

        return [
            'policies' => $policies,
            'action_catalog' => $actionCatalog,
            'requests' => $enriched,
            'roles' => $roles,
            'members' => $members,
            'approval_permissions' => $approvalPermissions,
            'summary' => [
                'pending_count' => $enriched->where('status', 'pending')->count(),
                'my_action_count' => $enriched->where('can_current_user_act', true)->count(),
                'approved_count' => $enriched->where('status', 'approved')->count(),
                'rejected_count' => $enriched->where('status', 'rejected')->count(),
                'active_policies_count' => $policies->where('is_active', true)->count(),
                'active_members_count' => $members->count(),
                'roles_count' => $roles->count(),
            ],
        ];
    }
}
