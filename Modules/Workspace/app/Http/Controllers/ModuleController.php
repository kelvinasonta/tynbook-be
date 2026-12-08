<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\CreateTenantBackupRequest;
use Modules\Workspace\Http\Requests\UpdateModulesRequest;
use Modules\Shared\Models\TenantBackup;
use Modules\Workspace\Services\ModuleWorkspaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModuleController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ModuleWorkspaceService $workspaceService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['dashboard.view', 'settings.view', 'settings.manage']);

        return response()->json($this->workspaceService->overview($business));
    }

    public function update(UpdateModulesRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'settings.manage');

        $payload = $this->workspaceService->updateEnabledModules(
            $business,
            $request->user(),
            $request->validated('enabled_modules'),
            $request->ip(),
        );

        return response()->json($payload);
    }

    public function updateFocus(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'settings.manage');

        $data = $request->validate([
            'focus_mode' => ['required', 'in:bank_bookkeeping,invoicing_bills,inventory_sales,full_accounting'],
        ]);

        $map = [
            'bank_bookkeeping' => ['finance', 'workforce', 'documents', 'communications', 'bi'],
            'invoicing_bills' => ['finance', 'workforce', 'documents', 'communications', 'bi'],
            'inventory_sales' => ['finance', 'crm', 'sales_orders', 'inventory', 'workforce', 'documents', 'communications', 'bi'],
            'full_accounting' => ['finance', 'crm', 'sales_orders', 'inventory', 'workforce', 'operations', 'documents', 'communications', 'workflows', 'bi'],
        ];

        $focus = $data['focus_mode'];
        $business->update(['focus_mode' => $focus]);

        $payload = $this->workspaceService->updateEnabledModules(
            $business->fresh(),
            $request->user(),
            $map[$focus],
            $request->ip(),
        );

        return response()->json($payload + ['focus_mode' => $focus]);
    }

    public function tenancyDetails(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.view', 'settings.manage']);

        return response()->json($this->workspaceService->tenancyDetails($business));
    }

    public function createBackup(CreateTenantBackupRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'settings.manage');

        $backup = $this->workspaceService->createBackup(
            $business,
            $request->user(),
            $request->validated('notes') ?? 'Manual workspace backup',
            $request->ip(),
        );

        return response()->json(['backup' => $backup], 201);
    }

    public function restoreBackup(Request $request, TenantBackup $backup): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($backup->business_id, $business);
        $this->authorizePermission($request, $business, 'settings.manage');

        $rows = $this->workspaceService->restoreBackup($business, $backup, $request->user(), $request->ip());

        return response()->json([
            'restored_rows' => $rows,
            'message' => "Restored {$rows} record(s) from backup #{$backup->id}.",
        ]);
    }
}
