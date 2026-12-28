<?php

namespace Modules\Workspace\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Workspace\Services\TeamService;

class ResendInvitationAction
{
    public function __construct(
        private readonly TeamService $teamService,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{invitation: TeamInvitation, accept_url: string}
     */
    public function execute(
        Business $business,
        TeamInvitation $invitation,
        User $actor,
        ?string $frontendUrl,
        ?string $ip,
    ): array {
        if (! in_array($invitation->status, [TeamInvitation::STATUS_PENDING, TeamInvitation::STATUS_EXPIRED], true)) {
            abort(422, 'Only pending or expired invitations can be resent.');
        }

        DB::transaction(function () use ($business, $invitation): void {
            /** @var Business $lockedBusiness */
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            $email = strtolower(trim((string) $invitation->email));
            if ($lockedBusiness->users()->whereRaw('LOWER(users.email) = ?', [$email])->exists()) {
                abort(422, 'This user is already a member of this organization.');
            }

            $isExpired = $invitation->status === TeamInvitation::STATUS_EXPIRED
                || ($invitation->expires_at && $invitation->expires_at->isPast());

            if ($isExpired && ! $this->entitlements->canInviteMember($lockedBusiness)) {
                abort(402, 'Team member limit reached on your current plan. Upgrade to add more members.');
            }

            $updates = [
                'status' => TeamInvitation::STATUS_PENDING,
                'expires_at' => now()->addDays(7),
                'last_sent_at' => now(),
            ];

            if ($isExpired) {
                $updates['token'] = Str::random(48);
            }

            $invitation->update($updates);
        });

        $emailSent = false;
        $acceptUrl = $this->teamService->dispatchInvitationEmail(
            $invitation->fresh(['business', 'inviter']),
            $frontendUrl,
            $emailSent
        );

        $this->audit->log($business, $actor, 'team.invitation_resent', $invitation, [
            'email' => $invitation->email,
            'email_sent' => $emailSent,
        ], $ip);

        return [
            'invitation' => $invitation->fresh('inviter:id,name,email'),
            'accept_url' => $acceptUrl,
            'email_sent' => $emailSent,
        ];
    }
}
