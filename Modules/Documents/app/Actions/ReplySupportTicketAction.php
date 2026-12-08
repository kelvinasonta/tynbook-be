<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\SupportTicketService;
use Illuminate\Support\Facades\DB;

class ReplySupportTicketAction
{
    public function __construct(
        private readonly SupportTicketService $tickets,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{reply: SupportTicketReply, ticket: SupportTicket}
     */
    public function execute(
        Business $business,
        SupportTicket $ticket,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): array {
        $reply = DB::transaction(function () use ($ticket, $actor, $validated): SupportTicketReply {
            $reply = SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $actor->id,
                'is_admin_reply' => false,
                'message' => $validated['message'],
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

        return [
            'reply' => $reply->load('user:id,name,email'),
            'ticket' => $this->tickets->loadDetails($ticket->fresh()),
        ];
    }
}
