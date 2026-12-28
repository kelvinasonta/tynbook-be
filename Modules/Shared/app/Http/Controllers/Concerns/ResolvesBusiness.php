<?php

namespace Modules\Shared\Http\Controllers\Concerns;

use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait ResolvesBusiness
{
    protected function business(Request $request, bool $allowPlanLocked = false): Business
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->is_suspended, 403, 'Your platform account has been suspended.');

        $headerOrgId = $request->header('X-Organization-Id') ?? $request->header('X-Business-Id');

        if ($headerOrgId !== null && $headerOrgId !== '') {
            $rawOrgId = trim((string) $headerOrgId);

            if (Str::isUuid($rawOrgId) || Str::isUlid($rawOrgId)) {
                $business = Business::where('uuid', $rawOrgId)->first();
            } elseif (ctype_digit($rawOrgId)) {
                $business = Business::find((int) $rawOrgId);
            } else {
                abort(400, 'Invalid organization identifier.');
            }

            abort_if(! $business, 404, 'Organization not found.');

            abort_if(
                $user->isSuspendedInBusiness($business->id),
                403,
                'Your membership in this organization has been suspended.'
            );
            abort_if(! $user->belongsToBusiness($business->id), 403, 'You do not have access to this organization.');

            abort_if($business->status === 'suspended', 403, 'This organization has been suspended by platform administration.');
            abort_if($business->status === 'archived', 403, 'This organization has been archived.');
            abort_if(! $allowPlanLocked && $business->status === 'plan_locked', 402, 'This organization is locked under your current plan. Upgrade to Enterprise to regain access.');

            return app(TenantDatabaseManager::class)->ensureProvisioned($business);
        }

        $business = $user->activeBusiness();

        abort_if(! $business, 404, 'No active business workspace found.');
        abort_if(
            $user->isSuspendedInBusiness($business->id),
            403,
            'Your membership in this organization has been suspended.'
        );
        abort_if(! $user->belongsToBusiness($business->id), 403, 'You do not have access to this organization.');
        abort_if($business->status === 'suspended', 403, 'This organization has been suspended by platform administration.');
        abort_if($business->status === 'archived', 403, 'This organization has been archived.');
        abort_if(! $allowPlanLocked && $business->status === 'plan_locked', 402, 'This organization is locked under your current plan. Upgrade to Enterprise to regain access.');

        return app(TenantDatabaseManager::class)->ensureProvisioned($business);
    }

    protected function authorizeModule(Business $business, string $moduleKey): void
    {
        abort_if(
            ! app(ModuleManager::class)->isEnabled($business, $moduleKey),
            403,
            "Module '{$moduleKey}' is disabled for this organization."
        );
    }

    protected function roleInBusiness(Request $request, Business $business): string
    {
        /** @var User $user */
        $user = $request->user();

        abort_if(
            $user->isSuspendedInBusiness($business->id),
            403,
            'Your membership in this organization has been suspended.'
        );

        $role = $user->roleInBusiness($business);

        abort_if($role === null, 403, 'You do not belong to this organization.');

        return $role;
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    protected function authorizeRole(Request $request, Business $business, array $allowedRoles): void
    {
        $role = $this->roleInBusiness($request, $business);

        abort_if(
            ! in_array($role, $allowedRoles, true),
            403,
            'Insufficient permissions for this organization action.'
        );
    }

    protected function authorizePermission(Request $request, Business $business, string $permission): void
    {
        $this->roleInBusiness($request, $business);

        /** @var User $user */
        $user = $request->user();
        $allowed = app(RoleService::class)->hasPermission($business, $user, $permission);

        abort_if(! $allowed, 403, "Missing required permission: {$permission}");
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function authorizeAnyPermission(Request $request, Business $business, array $permissions): void
    {
        $this->roleInBusiness($request, $business);

        /** @var User $user */
        $user = $request->user();
        $allowed = app(RoleService::class)->hasAnyPermission($business, $user, $permissions);

        abort_if(! $allowed, 403, 'Insufficient permissions for this action.');
    }

    protected function assertBelongsToBusiness(int $modelBusinessId, Business $business): void
    {
        abort_if($modelBusinessId !== $business->id, 404, 'Resource not found.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatOrganizationSummary(Business $org, User $user, ?int $activeBusinessId = null): array
    {
        $role = $org->pivot?->role ?? $user->roleInBusiness($org) ?? 'staff';

        return [
            ...(new BusinessResource($org))->resolve(),
            'users_count' => $org->users_count ?? null,
            'invoices_count' => $org->invoices_count ?? null,
            'role' => $role,
            'is_owner' => $org->owner_id === $user->id,
            'is_active' => $activeBusinessId !== null && $org->id === $activeBusinessId,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function userOrganizationsPayload(User $user, ?Business $active = null): array
    {
        $activeId = $active?->id ?? $user->activeBusiness()?->id;

        return $user->businesses()
            ->wherePivot('status', '!=', 'suspended')
            ->withCount(['users', 'invoices'])
            ->orderBy('businesses.id')
            ->get()
            ->map(fn (Business $org) => $this->formatOrganizationSummary($org, $user, $activeId))
            ->values()
            ->all();
    }

    protected function perPage(Request $request, int $default = 10, int $max = 100): int
    {
        return min($max, max(1, (int) $request->integer('per_page', $default)));
    }

    /**
     * @return array<string, int|null>
     */
    protected function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
