<?php

namespace Modules\Documents\Http\Controllers;

use Modules\Documents\Actions\CreateSupportTicketAction;
use Modules\Documents\Actions\ReplySupportTicketAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Documents\Http\Requests\ReplySupportTicketRequest;
use Modules\Documents\Http\Requests\StoreSupportTicketRequest;
use Modules\Workspace\Models\SupportTicket;
use Modules\Documents\Services\SupportTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function store(StoreSupportTicketRequest $request, CreateSupportTicketAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        $ticket = $action->execute($business, $request->user(), $request->validated(), $request->ip());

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

    public function reply(
        ReplySupportTicketRequest $request,
        SupportTicket $ticket,
        ReplySupportTicketAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);
        abort_if($ticket->business_id === null, 404, 'Resource not found.');
        $this->assertBelongsToBusiness((int) $ticket->business_id, $business);

        return response()->json(
            $action->execute($business, $ticket, $request->user(), $request->validated(), $request->ip()),
            201
        );
    }
}
