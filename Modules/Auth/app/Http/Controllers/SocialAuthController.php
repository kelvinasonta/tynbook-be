<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Actions\UnlinkSocialAccountAction;
use Modules\Auth\Http\Requests\ExchangeOAuthCodeRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Services\SocialAuthService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Shared\Exceptions\FeatureDisabledException;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\FeatureFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SocialAuthController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly SocialAuthService $socialAuthService,
        private readonly FeatureFlagService $featureFlags,
    ) {}

    public function providers(): JsonResponse
    {
        if (! $this->featureFlags->isEnabled('auth_social')) {
            return response()->json([
                'providers' => ['google' => false, 'github' => false],
            ]);
        }

        return response()->json([
            'providers' => $this->socialAuthService->availableProviders(),
        ]);
    }

    public function redirect(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        if (! $this->featureFlags->isEnabled('auth_social')) {
            throw new FeatureDisabledException('Social sign-in is temporarily disabled.');
        }

        return $this->socialAuthService->redirect($request, $provider);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        if (! $this->featureFlags->isEnabled('auth_social')) {
            throw new FeatureDisabledException('Social sign-in is temporarily disabled.');
        }

        return $this->socialAuthService->callback($request, $provider);
    }

    public function exchange(
        ExchangeOAuthCodeRequest $request,
        AuditLogger $audit,
    ): JsonResponse {
        if (! $this->featureFlags->isEnabled('auth_social')) {
            throw new FeatureDisabledException('Social sign-in is temporarily disabled.');
        }

        $context = RequestContextData::fromRequest($request);
        $result = $this->socialAuthService->exchange($request->validated('code'), $context);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if (! empty($result['business']) && ! empty($result['user'])) {
            $audit->log($result['business'], $result['user'], 'auth.login', $result['user'], [
                'method' => $result['user']->oauth_provider ?: 'oauth',
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ], $request->ip());
        }

        return response()->json([
            ...$result,
            'user' => new UserResource($result['user']),
            'business' => $result['business'] ? new BusinessResource($result['business']) : null,
            'organizations' => $this->userOrganizationsPayload($result['user'], $result['business']),
        ]);
    }

    public function unlink(Request $request, UnlinkSocialAccountAction $unlinkSocial): JsonResponse
    {
        $user = $request->user();

        if (! $user->oauth_provider) {
            return response()->json(['message' => 'No social account is currently linked.'], 422);
        }

        if (! $user->password) {
            return response()->json([
                'message' => 'Please set a password before disconnecting your social sign-in method.',
            ], 422);
        }

        $updated = $unlinkSocial->execute($user, $request->ip());

        return response()->json([
            'message' => 'Social sign-in method disconnected.',
            'user' => new UserResource($updated),
        ]);
    }
}
