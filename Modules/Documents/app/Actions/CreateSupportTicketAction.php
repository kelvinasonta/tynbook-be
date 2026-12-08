<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\SupportTicketService;
use Illuminate\Support\Facades\DB;

class CreateSupportTicketAction
{
    public function __construct(
        private readonly SupportTicketService $tickets,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): SupportTicket {
        $ticket = DB::transaction(function () use ($business, $actor, $validated): SupportTicket {
            $ticketNumber = $this->tickets->generateTicketNumber();
            $now = now();

            $ticket = SupportTicket::create([
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'ticket_number' => $ticketNumber,
                'subject' => $validated['subject'],
                'category' => $validated['category'] ?? 'general',
                'priority' => $validated['priority'] ?? 'normal',
                'status' => 'open',
                'last_reply_at' => $now,
            ]);

            SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $actor->id,
                'is_admin_reply' => false,
                'message' => $validated['message'],
            ]);

            return $ticket;
        });

        $this->audit->log($business, $actor, 'support_ticket.created', $ticket, [
            'ticket_number' => $ticket->ticket_number,
            'priority' => $ticket->priority,
            'category' => $ticket->category,
        ], $ipAddress);

        return $this->tickets->loadDetails($ticket);
    }
}
