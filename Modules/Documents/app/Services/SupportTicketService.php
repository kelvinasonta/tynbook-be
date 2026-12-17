<?php

namespace Modules\Documents\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Auth\Models\User;
use Modules\Documents\Actions\CreateSupportTicketAction;
use Modules\Documents\Actions\QuerySupportTicketsAction;
use Modules\Documents\Actions\ReplySupportTicketAction;
use Modules\Documents\Data\ReplySupportTicketData;
use Modules\Documents\Data\StoreSupportTicketData;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;

class SupportTicketService
{
    public function __construct(
        private readonly QuerySupportTicketsAction $queries,
        private readonly CreateSupportTicketAction $createAction,
        private readonly ReplySupportTicketAction $replyAction,
    ) {}

    public function paginateForBusiness(
        Business $business,
        string $status,
        string $priority,
        string $search,
        int $perPage,
    ): LengthAwarePaginator {
        return $this->queries->paginateForBusiness($business, $status, $priority, $search, $perPage);
    }

    public function loadDetails(SupportTicket $ticket): SupportTicket
    {
        return $this->queries->loadDetails($ticket);
    }

    public function create(Business $business, User $actor, StoreSupportTicketData $data, ?string $ipAddress = null): SupportTicket
    {
        return $this->createAction->execute($business, $actor, $data, $ipAddress);
    }

    /**
     * @return array{reply: \Modules\Workspace\Models\SupportTicketReply, ticket: SupportTicket}
     */
    public function reply(
        Business $business,
        SupportTicket $ticket,
        User $actor,
        ReplySupportTicketData $data,
        ?string $ipAddress = null,
    ): array {
        return $this->replyAction->execute($business, $ticket, $actor, $data, $ipAddress);
    }
}
