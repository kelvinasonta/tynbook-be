<?php

namespace Modules\Workspace\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Workspace\Models\Business;

class WorkflowEmailRequestedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly string $toEmail,
        public readonly string $ruleName,
        public readonly string $eventKey,
        public readonly string $message,
    ) {}
}
