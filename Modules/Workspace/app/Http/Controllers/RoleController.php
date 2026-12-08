<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\CreateRoleAction;
use Modules\Workspace\Actions\DeleteRoleAction;
use Modules\Workspace\Actions\UpdateRoleAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\StoreRoleRequest;
use Modules\Workspace\Http\Requests\UpdateRoleRequest;
use Modules\Workspace\Models\Role;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Services\RoleManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly RoleManagementService $roleManagementService,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        return response()->json([
            'catalog' => PermissionCatalog::catalog(),
            'all_permissions' => PermissionCatalog::allKeys(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['team.view', 'team.manage']);

        return response()->json($this->roleManagementService->listRolesWithCounts($business));
    }

    public function store(StoreRoleRequest $request, CreateRoleAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.manage');

        $role = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['role' => $role], 201);
    }

    public function update(UpdateRoleRequest $request, Role $role, UpdateRoleAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($role->business_id, $business);
        $this->authorizePermission($request, $business, 'team.manage');

        $updated = $action->execute($business, $role, $request->user(), $request->validated(), $request->ip());

        return response()->json(['role' => $updated]);
    }

    public function destroy(Request $request, Role $role, DeleteRoleAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($role->business_id, $business);
        $this->authorizePermission($request, $business, 'team.manage');

        $action->execute($business, $role, $request->user(), $request->ip());

        return response()->json(['message' => 'Role deleted.']);
    }
}
