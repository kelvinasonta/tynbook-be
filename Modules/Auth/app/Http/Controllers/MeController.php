<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Http\Resources\UserResource;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    use ResolvesBusiness;

    public function __invoke(Request $request, RoleService $roleService): JsonResponse
    {
        $user = $request->user();
        $business = $this->business($request);

        return response()->json([
            'user' => new UserResource($user),
            'business' => $business ? new BusinessResource($business) : null,
            'role' => $user->roleInBusiness($business),
            'permissions' => $roleService->effectivePermissions($business, $user),
            'organizations' => $this->userOrganizationsPayload($user, $business),
        ]);
    }
}
