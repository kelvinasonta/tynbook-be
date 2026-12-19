<?php

namespace Modules\Workspace\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\TeamInvitation;

class TeamInvitationAcceptedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly TeamInvitation $invitation,
        public readonly User $member,
        public readonly User $notifyUser,
    ) {}
}
