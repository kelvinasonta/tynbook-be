<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Modules\Auth\Services\LoginService;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Data\LoginData;
use Modules\Auth\Http\Requests\LoginRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;

class LoginController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly LoginService $loginService,
        private readonly AuthService $authService,
    ) {}


    public function __invoke(LoginRequest $request, RoleService $roleService, AuditLogger $audit): JsonResponse
    {
        $data = LoginData::fromRequest($request->validated());

        $context = RequestContextData::fromRequest($request);

        $result = $this->loginService->handle($data, $context);

        $user = $result['user'];
        $active = $result['business'];

        return response()->json([
            'token' => $this->authService->issueToken($user, $context),
            'user' => new UserResource($user),
            'business' => $active ? new BusinessResource($active) : null,
            'role' => $active ? $user->roleInBusiness($active) : null,
            'features' => $result['features'],
            'permissions' => $active ? $roleService->effectivePermissions($active, $user) : [],
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }
}
