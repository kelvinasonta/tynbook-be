<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\TeamService;

class ResendInvitationAction
{
    public function __construct(
        private readonly TeamService $teamService,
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
        if ($invitation->status !== TeamInvitation::STATUS_PENDING) {
            abort(422, 'Only pending invitations can be resent.');
        }

        $invitation->update([
            'expires_at' => now()->addDays(7),
            'last_sent_at' => now(),
        ]);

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
