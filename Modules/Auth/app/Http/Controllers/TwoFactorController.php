<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Auth\Actions\FindUserAction;
use Modules\Auth\Data\CurrentPasswordData;
use Modules\Auth\Data\TwoFactorChallengeData;
use Modules\Auth\Http\Requests\ConfirmTwoFactorRequest;
use Modules\Auth\Http\Requests\CurrentPasswordRequest;
use Modules\Auth\Http\Requests\TwoFactorChallengeRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Models\User;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Services\TwoFactorService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;
use Illuminate\Support\Str;

class TwoFactorController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly AuthService $authService,
        private readonly CacheService $cache,
        private readonly FindUserAction $findUser,
    ) {}

    public function setup(CurrentPasswordRequest $request): JsonResponse
    {
        return response()->json(
            $this->twoFactor->setupForUser($request->user(), CurrentPasswordData::fromRequest($request))
        );
    }

    public function confirm(ConfirmTwoFactorRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->twoFactor->confirm($user, (string) $request->validated('code'), $request->ip());

        return response()->json([
            'message' => 'Two-factor authentication enabled.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    public function regenerateRecoveryCodes(CurrentPasswordRequest $request): JsonResponse
    {
        try {
            $codes = $this->twoFactor->regenerateRecoveryCodesForUser(
                $request->user(),
                CurrentPasswordData::fromRequest($request),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disable(CurrentPasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->twoFactor->disableForUser($user, CurrentPasswordData::fromRequest($request));

        return response()->json([
            'message' => 'Two-factor authentication disabled.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    public function challenge(
        TwoFactorChallengeRequest $request,
        RoleService $roleService,
        FeatureFlagService $featureFlags,
    ): JsonResponse {
        $data = TwoFactorChallengeData::fromRequest($request);
        $user = $this->twoFactor->verifyChallengeToken($data, $this->cache, $this->findUser);

        $active = $user->activeBusiness();

        return response()->json([
            'token' => $this->authService->issueToken($user, $data->context),
            'user' => new UserResource($user),
            'business' => $active ? new BusinessResource($active) : null,
            'role' => $active ? $user->roleInBusiness($active) : null,
            'features' => $featureFlags->all(),
            'permissions' => $active ? $roleService->effectivePermissions($active, $user) : [],
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }

    public static function issueChallengeToken(User $user, CacheService $cache): string
    {
        $plain = Str::random(48);
        $cache->put(
            'two_factor_challenge:'.hash('sha256', $plain),
            ['user_id' => $user->id],
            600,
        );

        return $plain;
    }
}
