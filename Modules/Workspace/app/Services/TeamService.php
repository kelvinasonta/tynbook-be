<?php

namespace Modules\Workspace\Services;

use Illuminate\Support\Facades\Mail;
use Modules\Auth\Models\User;
use Modules\Notifications\Mail\TeamInvitationMail;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Actions\GetPublicInvitationAction;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Workspace\Models\TeamInvitation;
use Throwable;

class TeamService
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly GetPublicInvitationAction $getPublicInvitationAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listTeamData(Business $business): array
    {
        $this->roleService->ensureDefaultRoles($business);

        $rolesBySlug = $business->roles()->get()->keyBy('slug');

        $members = $business->users()
            ->select('users.id', 'users.uuid', 'users.name', 'users.email')
            ->get()
            ->map(function (User $u) use ($business, $rolesBySlug) {
                $roleSlug = (string) ($u->pivot->role ?? 'staff');
                $roleModel = $rolesBySlug->get($roleSlug);
                $overrides = $this->roleService->decodeOverrides($u->pivot->permission_overrides);

                return [
                    'id' => $u->id,
                    'uuid' => $u->uuid,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $roleSlug,
                    'role_id' => $u->pivot->role_id ?? $roleModel?->id,
                    'role_name' => $roleModel?->name ?? ucfirst($roleSlug),
                    'status' => $u->pivot->status ?? 'active',
                    'suspended_at' => $u->pivot->suspended_at,
                    'is_owner' => $u->id === $business->owner_id,
                    'permission_overrides' => $overrides,
                    'effective_permissions' => $this->roleService->effectivePermissions($business, $u),
                ];
            });

        $invitations = $business->invitations()
            ->with('inviter:id,uuid,name,email')
            ->latest('id')
            ->limit(50)
            ->get();

        return [
            'members' => $members,
            'invitations' => $invitations,
            'roles' => $rolesBySlug->values(),
            'catalog' => PermissionCatalog::catalog(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicInvitation(string $token): array
    {
        return $this->getPublicInvitationAction->execute($token);
    }

    public function guardRoleEscalation(User $actor, Business $business, Role $targetRole): void
    {
        if ($business->owner_id === $actor->id) {
            return;
        }

        $actorPerms = $this->roleService->effectivePermissions($business, $actor);
        $targetPerms = is_array($targetRole->permissions) ? $targetRole->permissions : [];

        if (array_diff($targetPerms, $actorPerms) !== []) {
            abort(403, 'You cannot assign a role containing permissions you do not hold.');
        }
    }

    public function guardMemberHierarchy(User $actor, User $target, Business $business): void
    {
        if ($business->owner_id === $actor->id) {
            return;
        }

        $actorPerms = $this->roleService->effectivePermissions($business, $actor);
        $targetPerms = $this->roleService->effectivePermissions($business, $target);

        if (array_diff($targetPerms, $actorPerms) !== []) {
            abort(403, 'You cannot modify a team member who holds higher permissions than your own.');
        }
    }

    public function dispatchInvitationEmail(
        TeamInvitation $invitation,
        ?string $frontendUrl = null,
        ?bool &$emailSent = null
    ): string {
        $base = SecurityHelpers::resolveTrustedFrontendUrl($frontendUrl);
        $acceptUrl = "{$base}/invite/{$invitation->token}";
        $emailSent = false;

        try {
            Mail::to($invitation->email)->send(new TeamInvitationMail($invitation, $acceptUrl));
            $emailSent = true;
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send team invitation email', [
                'invitation_id' => $invitation->id,
                'email' => $invitation->email,
                'error' => $e->getMessage(),
            ]);
        }

        return $acceptUrl;
    }

    /**
     * Resolve first, last, and full name from either split fields or a combined name.
     *
     * @param  array<string, mixed>  $validated
     * @return array{first_name: ?string, last_name: ?string, full_name: string}
     */
    public function resolveNames(array $validated): array
    {
        $firstName = trim((string) ($validated['first_name'] ?? ''));
        $lastName = trim((string) ($validated['last_name'] ?? ''));
        $rawName = trim((string) ($validated['name'] ?? ''));

        if ($firstName === '' && $rawName !== '') {
            $parts = preg_split('/\s+/', $rawName, 2) ?: [];
            $firstName = $parts[0] ?? $rawName;
            $lastName = $parts[1] ?? '';
        }

        $fullName = trim("{$firstName} {$lastName}");
        if ($fullName === '') {
            $fullName = $rawName;
        }

        return [
            'first_name' => $firstName !== '' ? $firstName : null,
            'last_name' => $lastName !== '' ? $lastName : null,
            'full_name' => $fullName,
        ];
    }
}
