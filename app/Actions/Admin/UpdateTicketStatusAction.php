<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpdateTicketStatusData;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\SupportTicket;

class UpdateTicketStatusAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, SupportTicket $ticket, UpdateTicketStatusData $data): SupportTicket
    {
        $updates = [
            'status' => $data->status,
            'resolved_at' => in_array($data->status, ['resolved', 'closed'], true)
                ? ($ticket->resolved_at ?? now())
                : null,
        ];

        if ($data->priority !== null) {
            $updates['priority'] = $data->priority;
        }
        if ($data->hasAssignedTo) {
            $updates['assigned_to'] = $data->assignedTo;
        }

        $ticket->update($updates);

        if ($ticket->business) {
            $this->audit->log($ticket->business, $admin, 'admin.support_ticket_updated', $ticket, [
                'ticket_number' => $ticket->ticket_number,
                'status' => $data->status,
            ], $data->ipAddress);
        }

        return $ticket->fresh()->load(['business:id,name,slug', 'user:id,name,email', 'assignee:id,name,email']);
    }
}
