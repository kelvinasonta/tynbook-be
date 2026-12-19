<?php

namespace Modules\Workspace\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class ApprovalStagePendingEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly string $subjectTitle,
        public readonly ?int $amountKobo,
        public readonly User $actor,
        public readonly User $approver,
    ) {}
}
