<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class RevokeInvitationAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, TeamInvitation $invitation, User $actor, ?string $ip): TeamInvitation
    {
        if ($invitation->status !== TeamInvitation::STATUS_PENDING) {
            abort(422, 'Only pending invitations can be revoked.');
        }

        $invitation->update([
            'status' => TeamInvitation::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);

        $this->audit->log($business, $actor, 'team.invitation_revoked', $invitation, [
            'email' => $invitation->email,
        ], $ip);

        return $invitation->fresh('inviter:id,name,email');
    }
}
