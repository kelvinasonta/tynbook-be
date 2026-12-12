<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\TeamService;
use Illuminate\Support\Str;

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
        if (! in_array($invitation->status, [TeamInvitation::STATUS_PENDING, TeamInvitation::STATUS_EXPIRED], true)) {
            abort(422, 'Only pending or expired invitations can be resent.');
        }

        $updates = [
            'status' => TeamInvitation::STATUS_PENDING,
            'expires_at' => now()->addDays(7),
            'last_sent_at' => now(),
        ];

        if ($invitation->status === TeamInvitation::STATUS_EXPIRED || ($invitation->expires_at && $invitation->expires_at->isPast())) {
            $updates['token'] = Str::random(48);
        }

        $invitation->update($updates);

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
