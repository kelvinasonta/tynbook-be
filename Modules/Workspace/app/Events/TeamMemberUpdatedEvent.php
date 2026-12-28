<?php

namespace Modules\Workspace\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class TeamMemberUpdatedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly User $actor,
        public readonly User $member,
        public readonly string $changeSummary,
        public readonly bool $removed = false,
    ) {}
}
