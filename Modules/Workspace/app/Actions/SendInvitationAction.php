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

class SendInvitationAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly RoleService $roleService,
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{invitation: TeamInvitation, accept_url: string}
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): array
    {
        $this->roleService->ensureDefaultRoles($business);

        if (! $this->entitlements->canInviteMember($business)) {
            abort(402, 'Team member limit reached on your current plan. Upgrade to add more members.');
        }

        if (strtolower(trim($validated['role'])) === 'owner') {
            abort(403, 'Cannot invite another user with the Owner role.');
        }

        $roleModel = $this->roleService->resolveRole($business, $validated['role']);
        if (! $roleModel || $roleModel->slug === 'owner') {
            abort($roleModel ? 403 : 422, 'Selected role does not exist or cannot be assigned.');
        }

        $this->teamService->guardRoleEscalation($actor, $business, $roleModel);

        $email = strtolower(trim($validated['email']));
        $alreadyMember = $business->users()->whereRaw('LOWER(users.email) = ?', [$email])->exists();
        if ($alreadyMember) {
            abort(422, 'This user is already a member of this organization.');
        }

        // Clean up any stale expired pending invitations for this email before issuing a fresh one
        $business->invitations()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', TeamInvitation::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->update(['status' => TeamInvitation::STATUS_EXPIRED]);

        $pendingExists = $business->invitations()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', TeamInvitation::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->exists();

        if ($pendingExists) {
            abort(422, 'A pending invitation already exists for this email.');
        }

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

        $invitation = TeamInvitation::create([
            'business_id' => $business->id,
            'invited_by' => $actor->id,
            'first_name' => $firstName !== '' ? $firstName : null,
            'last_name' => $lastName !== '' ? $lastName : null,
            'name' => $fullName,
            'email' => $email,
            'role' => $roleModel->slug,
            'role_id' => $roleModel->id,
            'token' => Str::random(48),
            'status' => TeamInvitation::STATUS_PENDING,
            'expires_at' => now()->addDays(7),
            'last_sent_at' => now(),
        ]);

        $emailSent = false;
        $acceptUrl = $this->teamService->dispatchInvitationEmail(
            $invitation->load(['business', 'inviter']),
            $validated['frontend_url'] ?? null,
            $emailSent
        );

        $this->audit->log($business, $actor, 'team.invitation_sent', $invitation, [
            'email' => $invitation->email,
            'role' => $invitation->role,
            'email_sent' => $emailSent,
        ], $ip);

        return [
            'invitation' => $invitation->load('inviter:id,name,email'),
            'accept_url' => $acceptUrl,
            'email_sent' => $emailSent,
        ];
    }
}
