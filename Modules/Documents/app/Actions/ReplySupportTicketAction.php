<?php

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Documents\Data\ReplySupportTicketData;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;

class ReplySupportTicketAction
{
    public function __construct(
        private readonly QuerySupportTicketsAction $ticketQueries,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{reply: SupportTicketReply, ticket: SupportTicket}
     */
    public function execute(
        Business $business,
        SupportTicket $ticket,
        User $actor,
        ReplySupportTicketData $data,
        ?string $ipAddress = null,
    ): array {
        $reply = DB::transaction(function () use ($ticket, $actor, $data): SupportTicketReply {
            $reply = SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $actor->id,
                'is_admin_reply' => false,
                'message' => $data->message,
            ]);

            $updates = ['last_reply_at' => now()];
            if (in_array($ticket->status, ['resolved', 'closed'], true)) {
                $updates['status'] = 'open';
                $updates['resolved_at'] = null;
            }
            $ticket->update($updates);

            return $reply;
        });

        $this->audit->log($business, $actor, 'support_ticket.replied', $ticket, [
            'ticket_number' => $ticket->ticket_number,
        ], $ipAddress);

        \Modules\Documents\Events\SupportTicketRepliedEvent::dispatch(
            $ticket->fresh(['business', 'user']),
            $actor,
            $data->message,
            false,
        );

        return [
            'reply' => $reply->load('user:id,uuid,name,email'),
            'ticket' => $this->ticketQueries->loadDetails($ticket->fresh()),
        ];
    }
}
