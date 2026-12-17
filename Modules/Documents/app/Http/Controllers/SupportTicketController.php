<?php

namespace Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Documents\Data\ReplySupportTicketData;
use Modules\Documents\Data\StoreSupportTicketData;
use Modules\Documents\Http\Requests\ReplySupportTicketRequest;
use Modules\Documents\Http\Requests\StoreSupportTicketRequest;
use Modules\Documents\Services\SupportTicketService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Workspace\Models\SupportTicket;

class SupportTicketController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly SupportTicketService $ticketService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        $paginator = $this->ticketService->paginateForBusiness(
            $business,
            (string) $request->query('status', ''),
            (string) $request->query('priority', ''),
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'tickets' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreSupportTicketRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        $ticket = $this->ticketService->create(
            $business,
            $request->user(),
            StoreSupportTicketData::fromRequest($request->validated()),
            $request->ip()
        );

        return response()->json(['ticket' => $ticket], 201);
    }

    public function show(Request $request, SupportTicket $ticket): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);
        abort_if($ticket->business_id === null, 404, 'Resource not found.');
        $this->assertBelongsToBusiness((int) $ticket->business_id, $business);

        return response()->json([
            'ticket' => $this->ticketService->loadDetails($ticket),
        ]);
    }

    public function reply(ReplySupportTicketRequest $request, SupportTicket $ticket): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);
        abort_if($ticket->business_id === null, 404, 'Resource not found.');
        $this->assertBelongsToBusiness((int) $ticket->business_id, $business);

        return response()->json(
            $this->ticketService->reply(
                $business,
                $ticket,
                $request->user(),
                ReplySupportTicketData::fromRequest($request->validated()),
                $request->ip()
            ),
            201
        );
    }
}
