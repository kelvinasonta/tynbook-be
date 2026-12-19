<?php

namespace Modules\Documents\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;

class SupportTicketCreatedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly User $actor,
        public readonly SupportTicket $ticket,
    ) {}
}
