<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Actions\FindUserAction;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Models\User;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Services\TwoFactorService;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;

class TwoFactorController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly AuthService $authService,
        private readonly CacheService $cache,
        private readonly FindUserAction $findUser,
    ) {}

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCurrentPasswordIfPresent($request, $user);

        return response()->json($this->twoFactor->provision($user));
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $user = $request->user();
        $this->twoFactor->confirm($user, (string) $data['code'], $request->ip());

        return response()->json([
            'message' => 'Two-factor authentication enabled.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $this->assertCurrentPasswordIfPresent($request, $user);

        return response()->json([
            'recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($user, $request->ip()),
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCurrentPasswordIfPresent($request, $user);
        $this->twoFactor->disable($user, $request->ip());

        return response()->json([
            'message' => 'Two-factor authentication disabled.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    public function challenge(
        Request $request,
        RoleService $roleService,
        FeatureFlagService $featureFlags,
    ): JsonResponse {
        $data = $request->validate([
            'two_factor_token' => ['required', 'string', 'min:16', 'max:128'],
            'code' => ['required', 'string', 'min:6', 'max:16'],
        ]);

        $cacheKey = 'two_factor_challenge:' . hash('sha256', (string) $data['two_factor_token']);
        $payload = $this->cache->get($cacheKey);
        $userId = is_array($payload) ? ($payload['user_id'] ?? null) : null;
        $user = $userId ? $this->findUser->byId((int) $userId) : null;

        if (! $user || ! $user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages([
                'two_factor_token' => ['Two-factor challenge has expired. Please sign in again.'],
            ]);
        }

        if (! $this->twoFactor->verifyChallenge($user, (string) $data['code'], $request->ip())) {
            throw ValidationException::withMessages([
                'code' => ['Invalid two-factor or recovery code.'],
            ]);
        }

        $this->cache->forget($cacheKey);
        $context = RequestContextData::fromRequest($request);
        $active = $user->activeBusiness();

        return response()->json([
            'token' => $this->authService->issueToken($user, $context),
            'user' => new UserResource($user),
            'business' => $active ? new BusinessResource($active) : null,
            'role' => $active ? $user->roleInBusiness($active) : null,
            'features' => $featureFlags->all(),
            'permissions' => $active ? $roleService->effectivePermissions($active, $user) : [],
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }

    private function assertCurrentPasswordIfPresent(Request $request, User $user): void
    {
        if (! $user->password) {
            return;
        }

        $data = $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Current password is incorrect.'],
            ]);
        }
    }

    public static function issueChallengeToken(User $user, CacheService $cache): string
    {
        $plain = Str::random(48);
        $cache->put(
            'two_factor_challenge:' . hash('sha256', $plain),
            ['user_id' => $user->id],
            600,
        );

        return $plain;
    }
}
