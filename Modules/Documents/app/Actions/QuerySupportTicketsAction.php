<?php

namespace Modules\Documents\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\SupportTicket;

class QuerySupportTicketsAction
{
    public function paginateForBusiness(
        Business $business,
        string $status,
        string $priority,
        string $search,
        int $perPage,
    ): LengthAwarePaginator {
        $status = trim($status);
        $priority = trim($priority);
        $search = trim($search);

        return SupportTicket::where('business_id', $business->id)
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($priority !== '' && $priority !== 'all', fn ($q) => $q->where('priority', $priority))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('ticket_number', 'like', "%{$escaped}%")
                        ->orWhere('subject', 'like', "%{$escaped}%")
                        ->orWhere('category', 'like', "%{$escaped}%");
                });
            })
            ->with(['user:id,uuid,name,email', 'assignee:id,uuid,name,email'])
            ->withCount('replies')
            ->latest('last_reply_at')
            ->latest('id')
            ->paginate($perPage);
    }

    public function loadDetails(SupportTicket $ticket): SupportTicket
    {
        return $ticket->load([
            'user:id,uuid,name,email',
            'assignee:id,uuid,name,email',
            'replies' => fn ($q) => $q->with('user:id,uuid,name,email')->orderBy('id'),
        ]);
    }

    public function generateTicketNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "TKT-{$year}-";

        $latest = SupportTicket::where('ticket_number', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('ticket_number');

        if (is_string($latest) && preg_match('/^TKT-\d{4}-(\d+)$/', $latest, $matches)) {
            $seq = ((int) $matches[1]) + 1;
        } else {
            $seq = SupportTicket::whereYear('created_at', (int) $year)->count() + 1;
        }

        while (SupportTicket::where('ticket_number', sprintf('%s%04d', $prefix, $seq))->exists()) {
            $seq++;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }
}
