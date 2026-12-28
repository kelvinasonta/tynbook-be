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
        abort_if($user->is_suspended, 403, 'Your platform account has been suspended.');

        $headerOrgId = $request->header('X-Organization-Id') ?? $request->header('X-Business-Id');
        $hasOrgHeader = $headerOrgId !== null && trim((string) $headerOrgId) !== '';
        $business = (! $hasOrgHeader && $user->is_super_admin && ! $user->activeBusiness())
            ? null
            : $this->business($request);

        return response()->json([
            'user' => new UserResource($user),
            'business' => $business ? new BusinessResource($business) : null,
            'role' => $business ? $user->roleInBusiness($business) : null,
            'permissions' => $business ? $roleService->effectivePermissions($business, $user) : [],
            'organizations' => $this->userOrganizationsPayload($user, $business),
        ]);
    }
}
