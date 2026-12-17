<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Data\UpdateWorkspaceFocusData;
use Modules\Workspace\Http\Requests\CreateTenantBackupRequest;
use Modules\Workspace\Http\Requests\UpdateModulesRequest;
use Modules\Workspace\Http\Requests\UpdateWorkspaceFocusRequest;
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

    public function updateFocus(UpdateWorkspaceFocusRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'settings.manage');

        $dto = UpdateWorkspaceFocusData::fromRequest($request->validated());

        return response()->json(
            $this->workspaceService->updateFocus($business, $request->user(), $dto, $request->ip())
        );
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
