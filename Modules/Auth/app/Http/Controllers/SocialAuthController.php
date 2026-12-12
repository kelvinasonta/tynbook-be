<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\ExchangeOAuthCodeRequest;
use Modules\Auth\Services\SocialAuthService;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class SocialAuthController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly SocialAuthService $socialAuthService,
    ) {}

    public function providers(): JsonResponse
    {
        return response()->json([
            'providers' => $this->socialAuthService->availableProviders(),
        ]);
    }

    public function redirect(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        return $this->socialAuthService->redirect($request, $provider);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        return $this->socialAuthService->callback($request, $provider);
    }

    public function exchange(ExchangeOAuthCodeRequest $request, AuditLogger $audit): JsonResponse
    {
        $result = $this->socialAuthService->exchange($request->validated('code'));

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
            'organizations' => $this->userOrganizationsPayload($result['user'], $result['business']),
        ]);
    }
}
