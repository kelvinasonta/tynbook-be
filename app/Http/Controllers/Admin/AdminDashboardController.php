<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Services\Admin\AdminDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDashboardController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly AdminDashboardService $dashboard,
    ) {}

    public function analytics(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->dashboard->analytics());
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $businessId = $request->query('business_id');
        $paginator = $this->dashboard->paginateAuditLogs(
            is_string($businessId) || is_int($businessId) ? (string) $businessId : null,
            trim((string) $request->query('action', '')),
            trim((string) $request->query('search', '')),
            $request->integer('per_page', 25),
        );

        return response()->json([
            'audit_logs' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function systemHealth(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->dashboard->systemHealth());
    }

    public function retryFailedJob(Request $request, string $id): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->dashboard->retryFailedJob($id));
    }

    public function flushFailedJobs(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->dashboard->flushFailedJobs());
    }
}
