<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, [
            'settings.view',
            'settings.manage',
            'team.view',
            'team.manage',
            'reports.view',
        ]);

        $paginator = $this->auditLogService->paginateForBusiness(
            $business,
            [
                'search' => $request->query('search', ''),
                'action' => $request->query('action', ''),
                'category' => $request->query('category', ''),
                'user_id' => $request->query('user_id'),
                'from_date' => $request->query('from_date'),
                'to_date' => $request->query('to_date'),
            ],
            $this->perPage($request, 25),
        );

        return response()->json([
            'audit_logs' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
            'actors' => $this->auditLogService->listActors($business),
            'retention_days' => (int) ($business->audit_retention_days ?: 2555),
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, [
            'settings.view',
            'settings.manage',
            'reports.export',
            'team.manage',
        ]);

        return $this->auditLogService->streamCsv($business, (string) $request->query('format', 'csv'));
    }
}
