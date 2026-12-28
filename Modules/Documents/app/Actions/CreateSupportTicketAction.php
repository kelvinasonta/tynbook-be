<?php

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Documents\Data\StoreSupportTicketData;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;

class CreateSupportTicketAction
{
    public function __construct(
        private readonly QuerySupportTicketsAction $ticketQueries,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        User $actor,
        StoreSupportTicketData $data,
        ?string $ipAddress = null,
    ): SupportTicket {
        $ticket = DB::transaction(function () use ($business, $actor, $data): SupportTicket {
            $ticketNumber = $this->ticketQueries->generateTicketNumber();
            $now = now();

            $ticket = SupportTicket::create([
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'ticket_number' => $ticketNumber,
                'subject' => $data->subject,
                'category' => $data->category,
                'priority' => $data->priority,
                'status' => 'open',
                'last_reply_at' => $now,
            ]);

            SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $actor->id,
                'is_admin_reply' => false,
                'message' => $data->message,
            ]);

            return $ticket;
        });

        $this->audit->log($business, $actor, 'support_ticket.created', $ticket, [
            'ticket_number' => $ticket->ticket_number,
            'priority' => $ticket->priority,
            'category' => $ticket->category,
        ], $ipAddress);

        \Modules\Documents\Events\SupportTicketCreatedEvent::dispatch($business, $actor, $ticket);

        return $this->ticketQueries->loadDetails($ticket);
    }
}
