<?php

namespace App\Actions\Admin;

use App\Data\Admin\ReplySupportTicketData;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Documents\Events\SupportTicketRepliedEvent;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;

class ReplySupportTicketAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{reply: SupportTicketReply, ticket: SupportTicket}
     */
    public function execute(User $admin, SupportTicket $ticket, ReplySupportTicketData $data): array
    {
        $reply = DB::transaction(function () use ($ticket, $admin, $data): SupportTicketReply {
            $reply = SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $admin->id,
                'is_admin_reply' => true,
                'message' => $data->message,
            ]);

            $nextStatus = $data->status ?? ($ticket->status === 'open' ? 'in_progress' : $ticket->status);

            $ticket->update([
                'assigned_to' => $ticket->assigned_to ?? $admin->id,
                'last_reply_at' => now(),
                'status' => $nextStatus,
                'resolved_at' => in_array($nextStatus, ['resolved', 'closed'], true)
                    ? ($ticket->resolved_at ?? now())
                    : null,
            ]);

            return $reply;
        });

        if ($ticket->business) {
            $this->audit->log($ticket->business, $admin, 'admin.support_ticket_replied', $ticket, [
                'ticket_number' => $ticket->ticket_number,
                'status' => $ticket->fresh()->status,
            ], $data->ipAddress);
        }

        SupportTicketRepliedEvent::dispatch(
            $ticket->fresh(['business', 'user']),
            $admin,
            $data->message,
            true,
        );

        return [
            'reply' => $reply->load('user:id,name,email'),
            'ticket' => $ticket->fresh()->load([
                'business:id,name,slug',
                'user:id,name,email',
                'assignee:id,name,email',
                'replies' => fn ($q) => $q->with('user:id,name,email')->orderBy('id'),
            ]),
        ];
    }
}
