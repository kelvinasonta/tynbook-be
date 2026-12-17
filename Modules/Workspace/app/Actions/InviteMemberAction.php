<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\RoleService;
use Modules\Workspace\Services\TeamService;
use Illuminate\Support\Str;

class InviteMemberAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly RoleService $roleService,
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): array
    {
        $this->roleService->ensureDefaultRoles($business);

        if (! $this->entitlements->canInviteMember($business)) {
            abort(402, 'Team member limit reached on your current plan. Upgrade to add more members.');
        }

        if (strtolower(trim($validated['role'])) === 'owner') {
            abort(403, 'Cannot assign the Owner role.');
        }

        $roleModel = $this->roleService->resolveRole($business, $validated['role']);
        if (! $roleModel || $roleModel->slug === 'owner') {
            abort($roleModel ? 403 : 422, 'Selected role does not exist or cannot be assigned.');
        }

        $this->teamService->guardRoleEscalation($actor, $business, $roleModel);

        $names = $this->teamService->resolveNames($validated);
        $email = strtolower(trim($validated['email']));
        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'first_name' => $names['first_name'],
                'last_name' => $names['last_name'],
                'name' => $names['full_name'],
                'password' => Str::random(24),
            ]
        );

        if ($business->users()->where('users.id', $user->id)->exists()) {
            abort(422, 'User is already a member of this business.');
        }

        $business->users()->attach($user->id, [
            'role' => $roleModel->slug,
            'role_id' => $roleModel->id,
            'status' => 'active',
        ]);

        if ($user->active_business_id === null) {
            $user->forceFill(['active_business_id' => $business->id])->save();
        }

        TeamInvitation::create([
            'business_id' => $business->id,
            'invited_by' => $actor->id,
            'first_name' => $user->first_name ?? $names['first_name'],
            'last_name' => $user->last_name ?? $names['last_name'],
            'name' => $user->name,
            'email' => $user->email,
            'role' => $roleModel->slug,
            'role_id' => $roleModel->id,
            'token' => Str::random(48),
            'status' => TeamInvitation::STATUS_ACCEPTED,
            'expires_at' => now()->addDays(7),
            'last_sent_at' => now(),
            'accepted_at' => now(),
        ]);

        $this->audit->log($business, $actor, 'team.member_invited', $user, [
            'email' => $user->email,
            'role' => $roleModel->slug,
        ], $ip);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $roleModel->slug,
            'role_id' => $roleModel->id,
            'role_name' => $roleModel->name,
            'status' => 'active',
            'is_owner' => false,
            'effective_permissions' => $this->roleService->effectivePermissions($business, $user),
        ];
    }
}
