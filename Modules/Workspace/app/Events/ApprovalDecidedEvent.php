<?php

namespace Modules\Workspace\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class ApprovalDecidedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly string $subjectTitle,
        public readonly User $actor,
        public readonly User $requester,
        public readonly string $decision,
        public readonly ?string $note = null,
    ) {}
}
