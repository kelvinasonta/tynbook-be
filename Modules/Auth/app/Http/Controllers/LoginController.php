<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Auth\Services\LoginService;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Data\LoginData;
use Modules\Auth\Http\Requests\LoginRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Exceptions\FeatureDisabledException;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Auth\Exceptions\TwoFactorRequired;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;

class LoginController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly LoginService $loginService,
        private readonly AuthService $authService,
    ) {}


    public function __invoke(
        LoginRequest $request,
        RoleService $roleService,
        FeatureFlagService $featureFlags,
        CacheService $cache,
    ): JsonResponse {
        // Feature Flag
        if (! $featureFlags->isEnabled('auth_login')) {
            throw new FeatureDisabledException('Login is temporarily disabled.');
        }

        $data = LoginData::fromRequest($request->validated());

        $context = RequestContextData::fromRequest($request);

        $result = $this->loginService->handle($data, $context);

        $user = $result['user'];
        $active = $result['business'];

        if ($user->hasTwoFactorEnabled()) {
            throw new TwoFactorRequired(meta: [
                'two_factor_token' => TwoFactorController::issueChallengeToken($user, $cache),
            ]);
        }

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
