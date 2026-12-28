<?php

namespace Modules\Documents\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\SupportTicket;

class SupportTicketRepliedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly User $replier,
        public readonly string $replyMessage,
        public readonly bool $isAdminReply,
    ) {}
}
