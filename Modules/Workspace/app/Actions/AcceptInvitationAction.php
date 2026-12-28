<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AcceptInvitationAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{token: ?string, user: User, business: Business, role: ?string, permissions: array<int, string>}
     */
    public function execute(
        string $token,
        ?User $authUser,
        array $validated,
        ?string $ip,
        bool $issueToken = true,
    ): array {
        $invitation = TeamInvitation::where('token', $token)->firstOrFail();

        if ($invitation->status !== TeamInvitation::STATUS_PENDING) {
            abort(422, "This invitation is {$invitation->status}.");
        }

        if ($invitation->expires_at->isPast()) {
            $invitation->update(['status' => TeamInvitation::STATUS_EXPIRED]);
            abort(422, 'This invitation has expired. Ask the owner to resend it.');
        }

        $business = $invitation->business;
        abort_if($business->status === 'suspended', 403, 'This organization has been suspended by platform administration.');
        abort_if($business->status === 'archived', 403, 'This organization has been archived.');
        abort_if($business->status === 'plan_locked', 402, 'This organization is locked under its current plan.');
        $this->roleService->ensureDefaultRoles($business);

        $email = strtolower($invitation->email);

        $user = DB::transaction(function () use ($business, $authUser, $email, $validated, $invitation): User {
            /** @var Business $lockedBusiness */
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $lockedInvitation = TeamInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($lockedInvitation->status !== TeamInvitation::STATUS_PENDING) {
                abort(422, "This invitation is {$lockedInvitation->status}.");
            }

            if ($authUser) {
                if ($authUser->is_suspended) {
                    abort(403, 'This account is suspended.');
                }
                if (strtolower($authUser->email) !== $email) {
                    abort(403, 'Signed-in account email does not match the invitation email.');
                }
                $user = $authUser;
            } else {
                $existing = User::where('email', $email)->first();
                if ($existing) {
                    if ($existing->is_suspended) {
                        abort(403, 'This account is suspended.');
                    }
                    if (empty($validated['password']) || ! Hash::check($validated['password'], (string) $existing->password)) {
                        abort(422, 'Please provide your existing account password to accept this invitation.');
                    }
                    $user = $existing;
                } else {
                    if (empty($validated['password'])) {
                        abort(422, 'Please set a password (min 8 characters) to activate your account.');
                    }
                    $firstName = trim((string) ($validated['first_name'] ?? '')) ?: trim((string) ($invitation->first_name ?? ''));
                    $lastName = trim((string) ($validated['last_name'] ?? '')) ?: trim((string) ($invitation->last_name ?? ''));
                    $resolvedName = trim("{$firstName} {$lastName}");
                    if ($resolvedName === '') {
                        $resolvedName = trim((string) ($validated['name'] ?? '')) ?: $invitation->name;
                    }

                    $user = User::create([
                        'name' => $resolvedName,
                        'first_name' => $firstName !== '' ? $firstName : null,
                        'last_name' => $lastName !== '' ? $lastName : null,
                        'email' => $email,
                        'password' => $validated['password'],
                        'email_verified_at' => now(),
                    ]);
                }
            }

            $roleModel = $this->roleService->resolveRole($business, $lockedInvitation->role);
            $existingMember = $business->users()->where('users.id', $user->id)->first();

            if ($existingMember && ($existingMember->pivot->status ?? 'active') === 'suspended') {
                abort(403, 'Your membership in this organization is suspended.');
            }

            if (! $existingMember) {
                $limit = $this->entitlements->planFor($lockedBusiness)['team_members_limit'] ?? null;
                if ($limit !== null && $lockedBusiness->users()->count() >= $limit) {
                    abort(402, 'Team member limit reached on the current workspace plan.');
                }

                $lockedBusiness->users()->attach($user->id, [
                    'role' => $lockedInvitation->role,
                    'role_id' => $roleModel?->id,
                    'status' => 'active',
                ]);
            }

            $user->forceFill(['active_business_id' => $business->id])->save();

            $lockedInvitation->update([
                'status' => TeamInvitation::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ]);

            return $user;
        });

        $this->audit->log($business, $user, 'team.invitation_accepted', $invitation, [
            'email' => $user->email,
            'role' => $invitation->role,
        ], $ip);

        $inviter = $invitation->invited_by ? User::find($invitation->invited_by) : null;
        $notifyUser = ($inviter && filter_var($inviter->email, FILTER_VALIDATE_EMAIL)) ? $inviter : $business->owner;
        if ($notifyUser && $notifyUser->id !== $user->id) {
            \Modules\Workspace\Events\TeamInvitationAcceptedEvent::dispatch($business, $invitation, $user, $notifyUser);
        }

        $authToken = $issueToken ? $user->createToken('spa-token')->plainTextToken : null;
        $freshUser = $user->fresh();
        $freshBiz = $business->fresh();

        return [
            'token' => $authToken,
            'user' => $freshUser,
            'business' => $freshBiz,
            'role' => $freshUser->roleInBusiness($freshBiz),
            'permissions' => $this->roleService->effectivePermissions($freshBiz, $freshUser),
        ];
    }
}
