<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalPolicy;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class ApprovalService
{
    public function __construct(
        private readonly ApprovalWorkflowService $workflows,
        private readonly TenantDatabaseManager $tenancy,
        private readonly RoleService $roleService,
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

        [$policies, $requests] = $this->tenancy->runForBusiness($business, function () use ($statusFilter, $subjectType, $subjectId): array {
            $policies = ApprovalPolicy::orderBy('id')->get();

            $requests = ApprovalRequest::query()
                ->with('steps')
                ->when($statusFilter && $statusFilter !== 'all', fn ($q) => $q->where('status', $statusFilter))
                ->when($subjectType, fn ($q) => $q->where('subject_type', $subjectType))
                ->when($subjectId, fn ($q) => $q->where('subject_id', (int) $subjectId))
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
                'role' => $u->pivot->role,
            ])
            ->values();

        return [
            'policies' => $policies,
            'action_catalog' => ApprovalWorkflowService::actionCatalog(),
            'requests' => $enriched,
            'roles' => $roles,
            'members' => $members,
            'summary' => [
                'pending_count' => $enriched->where('status', 'pending')->count(),
                'my_action_count' => $enriched->where('can_current_user_act', true)->count(),
                'approved_count' => $enriched->where('status', 'approved')->count(),
                'rejected_count' => $enriched->where('status', 'rejected')->count(),
                'active_policies_count' => $policies->where('is_active', true)->count(),
            ],
        ];
    }
}
