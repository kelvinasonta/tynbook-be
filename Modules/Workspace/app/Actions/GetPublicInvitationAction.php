<?php

namespace Modules\Workspace\Actions;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\TeamInvitation;

class GetPublicInvitationAction
{
    /**
     * @return array<string, mixed>
     */
    public function execute(string $token): array
    {
        $invitation = TeamInvitation::where('token', $token)
            ->with(['business:id,uuid,name,logo_path,brand_color,accent_color,tagline,updated_at', 'inviter:id,uuid,name'])
            ->firstOrFail();

        if ($invitation->status === TeamInvitation::STATUS_PENDING && $invitation->expires_at->isPast()) {
            $invitation->update(['status' => TeamInvitation::STATUS_EXPIRED]);
        }

        return [
            'invitation' => [
                'first_name' => $invitation->first_name,
                'last_name' => $invitation->last_name,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'role' => $invitation->role,
                'status' => $invitation->status,
                'expires_at' => $invitation->expires_at,
                'business' => $invitation->business,
                'inviter' => $invitation->inviter,
                'existing_user' => User::where('email', strtolower($invitation->email))->exists(),
            ],
        ];
    }
}
