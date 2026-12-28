<?php

namespace Modules\Auth\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use Modules\Auth\Actions\FindOrCreateSocialUserAction;
use Modules\Auth\Actions\FindUserAction;
use Modules\Auth\Actions\RevokeUserSessionsAction;
use Modules\Auth\Models\User;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Throwable;

class SocialAuthService
{
    private const ALLOWED_PROVIDERS = ['google', 'github'];

    public function __construct(
        private readonly FindOrCreateSocialUserAction $findOrCreateUser,
        private readonly TenantDatabaseManager $tenancy,
        private readonly RoleService $roleService,
        private readonly CacheService $cache,
        private readonly AuthService $authService,
        private readonly RevokeUserSessionsAction $revokeSessions,
        private readonly FindUserAction $findUser,
    ) {}

    /**
     * @return array<string, bool>
     */
    public function availableProviders(): array
    {
        return [
            'google' => $this->isConfigured('google'),
            'github' => $this->isConfigured('github'),
        ];
    }

    public function redirect(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        $provider = strtolower(trim($provider));
        $mode = $request->query('mode') === 'register' ? 'register' : 'login';
        $appRedirect = $this->sanitizeAppRedirect(
            is_string($request->query('app_redirect')) ? $request->query('app_redirect') : null
        );

        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            return $this->errorRedirect('Unsupported sign-in provider.', $mode, $appRedirect);
        }

        if (! $this->isConfigured($provider)) {
            $label = $provider === 'google' ? 'Google' : 'GitHub';
            $message = "{$label} sign-in is unavailable";

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 400);
            }

            return $this->errorRedirect($message, $mode, $appRedirect);
        }

        $state = Str::random(48);
        $this->cache->put("oauth_state:{$state}", [
            'provider' => $provider,
            'mode' => $mode,
            'app_redirect' => $appRedirect,
        ], now()->addMinutes(10));

        /** @var \Laravel\Socialite\Two\AbstractProvider $driver */
        $driver = Socialite::driver($provider);

        return $driver->stateless()
            ->with(['state' => $state])
            ->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $provider = strtolower(trim($provider));
        $state = (string) $request->query('state', '');
        $statePayload = $state !== '' ? $this->cache->pull("oauth_state:{$state}") : null;
        $mode = is_array($statePayload) && ($statePayload['mode'] ?? 'login') === 'register'
            ? 'register'
            : 'login';
        $appRedirect = is_array($statePayload)
            ? $this->sanitizeAppRedirect($statePayload['app_redirect'] ?? null)
            : null;

        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            return $this->errorRedirect('Unsupported sign-in provider.', $mode, $appRedirect);
        }

        if ($request->filled('error')) {
            return $this->errorRedirect('Sign-in was cancelled before completion.', $mode, $appRedirect);
        }

        if (! is_array($statePayload) || ($statePayload['provider'] ?? null) !== $provider) {
            return $this->errorRedirect('Your OAuth sign-in session expired. Please try again.', $mode, $appRedirect);
        }

        if (! $this->isConfigured($provider)) {
            return $this->errorRedirect('OAuth provider is not configured on this server.', $mode, $appRedirect);
        }

        try {
            /** @var \Laravel\Socialite\Two\AbstractProvider $driver */
            $driver = Socialite::driver($provider);
            $socialUser = $driver->stateless()->user();
        } catch (Throwable) {
            return $this->errorRedirect('Unable to verify your account with ' . ucfirst($provider) . '. Please try again.', $mode, $appRedirect);
        }

        $providerId = trim((string) $socialUser->getId());
        $email = strtolower(trim((string) $socialUser->getEmail()));
        $name = trim((string) ($socialUser->getName() ?: $socialUser->getNickname() ?: 'Business Owner'));
        $avatarUrl = $socialUser->getAvatar();

        if ($providerId === '' || $email === '') {
            return $this->errorRedirect(
                'Your ' . ucfirst($provider) . ' account did not share a verified email address.',
                $mode,
                $appRedirect
            );
        }

        $raw = method_exists($socialUser, 'getRaw') ? $socialUser->getRaw() : [];
        if (is_array($raw) && $raw !== []) {
            $explicitUnverified = ($raw['email_verified'] ?? null) === false
                || ($raw['verified_email'] ?? null) === false;
            $googleMissingVerified = $provider === 'google'
                && ($raw['email_verified'] ?? null) !== true
                && ($raw['verified_email'] ?? null) !== true;

            if ($explicitUnverified || $googleMissingVerified) {
                return $this->errorRedirect(
                    'Please verify your email address with ' . ucfirst($provider) . ' before signing in.',
                    $mode,
                    $appRedirect
                );
            }
        }

        try {
            [$user, $createdBusiness, $isNewUser] = $this->findOrCreateUser->execute(
                $provider,
                $providerId,
                $email,
                $name,
                $avatarUrl,
            );
        } catch (\DomainException $e) {
            return $this->errorRedirect($e->getMessage(), $mode, $appRedirect);
        }

        if ($user->is_suspended) {
            return $this->errorRedirect('Your platform account has been suspended.', $mode, $appRedirect);
        }

        if ($createdBusiness instanceof Business) {
            $this->tenancy->provision($createdBusiness);
        } else {
            $active = $user->activeBusiness();
            if ($active && $user->active_business_id === null) {
                app(\Modules\Auth\Actions\SetActiveBusinessAction::class)->execute($user, $active);
            }
            if ($active && $active->status === 'active') {
                $this->tenancy->ensureProvisioned($active);
            }
        }

        $exchangeCode = Str::random(48);

        $this->cache->put("oauth_exchange:{$exchangeCode}", [
            'user_id' => $user->id,
            'is_new_user' => $isNewUser,
        ], now()->addMinutes(2));

        if ($appRedirect !== null) {
            return redirect()->away($this->appendQuery($appRedirect, ['code' => $exchangeCode]));
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        return redirect()->away("{$frontendUrl}/auth/callback?code={$exchangeCode}");
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    public function exchange(
        string $code,
        RequestContextData $context = new RequestContextData(),
    ): array|JsonResponse {
        $payload = $this->cache->pull('oauth_exchange:' . $code);
        if (! is_array($payload) || (empty($payload['user_id']) && empty($payload['token']))) {
            return response()->json([
                'message' => 'Your social sign-in session expired or was already used. Please try again.',
            ], 422);
        }

        $accessToken = null;
        $plainTextToken = null;
        if (! empty($payload['token'])) {
            $plainTextToken = (string) $payload['token'];
            $accessToken = PersonalAccessToken::findToken($plainTextToken);
            $user = $accessToken?->tokenable;
        } else {
            $user = $this->findUser->byId((int) $payload['user_id']);
        }

        if (! $user instanceof User) {
            return response()->json([
                'message' => 'Unable to complete sign-in. Please try again.',
            ], 401);
        }

        if ($user->is_suspended) {
            if ($accessToken instanceof PersonalAccessToken) {
                $this->revokeSessions->revokeTokenById($user, $accessToken->id);
            }

            return response()->json(['message' => 'Your platform account has been suspended.'], 403);
        }

        $issuedToken = $plainTextToken ?? $this->authService->issueToken($user, $context);
        $active = $user->activeBusiness();
        $isNewUser = (bool) ($payload['is_new_user'] ?? false);

        return [
            'token' => $issuedToken,
            'user' => $user->fresh(),
            'business' => $active,
            'role' => $active ? $user->roleInBusiness($active) : null,
            'permissions' => $active
                ? ($isNewUser ? PermissionCatalog::allKeys() : $this->roleService->effectivePermissions($active, $user))
                : [],
            'is_new_user' => $isNewUser,
        ];
    }

    private function isConfigured(string $provider): bool
    {
        return filled(config("services.{$provider}.client_id"))
            && filled(config("services.{$provider}.client_secret"));
    }

    private function errorRedirect(string $message, string $mode = 'login', ?string $appRedirect = null): RedirectResponse
    {
        if ($appRedirect !== null) {
            return redirect()->away($this->appendQuery($appRedirect, [
                'mode' => $mode,
                'oauth_error' => $message,
            ]));
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $query = http_build_query([
            'mode' => $mode,
            'oauth_error' => $message,
        ]);

        return redirect()->away("{$frontendUrl}/auth?{$query}");
    }

    private function sanitizeAppRedirect(?string $candidate): ?string
    {
        if (! is_string($candidate)) {
            return null;
        }

        $trimmed = trim($candidate);
        if ($trimmed === '' || preg_match('/[\r\n\s]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === 'tynbook') {
            return $trimmed;
        }

        if (in_array($scheme, ['exp', 'exps'], true)) {
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (app()->environment('local', 'testing') || in_array($host, ['localhost', '127.0.0.1'], true)) {
                return $trimmed;
            }

            return null;
        }

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $frontendHost = strtolower((string) (parse_url((string) config('app.frontend_url', ''), PHP_URL_HOST) ?? ''));
        $allowedHosts = array_filter(['localhost', '127.0.0.1', $frontendHost]);

        return in_array($host, $allowedHosts, true) ? $trimmed : null;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function appendQuery(string $baseUrl, array $params): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl . $separator . http_build_query($params);
    }
}
