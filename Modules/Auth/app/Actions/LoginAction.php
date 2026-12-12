<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Auth\Data\LoginData;
use Modules\Auth\Events\EmailVerificationRequested;
use Modules\Auth\Exceptions\AccountSuspended;
use Modules\Auth\Exceptions\EmailNotVerified;
use Modules\Auth\Exceptions\InvalidCredentials;
use Modules\Auth\Exceptions\TooManyLoginAttempts;
use Modules\Auth\Models\User;
use Modules\Auth\Services\AuthService;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Services\CacheService;

class LoginAction
{
    public function __construct(
        private readonly LoginAttemptAction $loginAttemptAction,
    ) {}

    public function execute(
        LoginData $data,
        RequestContextData $context = new RequestContextData(),
    ): User {
        $throttleKey = Str::transliterate(Str::lower($data->email) . '|' . ($context->ipAddress ?? 'unknown'));

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $this->loginAttemptAction->execute($data->email, false, $context, 'rate_limited');
            throw new TooManyLoginAttempts(RateLimiter::availableIn($throttleKey));
        }

        $user = User::whereRaw('LOWER(email) = ?', [$data->email])->first();

        if (! $user || ! Hash::check($data->password, (string) $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            $this->loginAttemptAction->execute($data->email, false, $context, 'invalid_credentials', $user?->id);
            throw new InvalidCredentials();
        }

        if ($user->is_suspended) {
            RateLimiter::hit($throttleKey, 60);
            $this->loginAttemptAction->execute($data->email, false, $context, 'account_suspended', $user->id);
            throw new AccountSuspended();
        }

        if (! $user->hasVerifiedEmail()) {
            $this->loginAttemptAction->execute($data->email, false, $context, 'email_not_verified', $user->id);

            $sendAction = app(SendEmailVerificationAction::class);
            $cache = app(CacheService::class);
            $hasActiveCode = $cache->has($sendAction->cacheKey($user->id));
            $cooldownUntil = (int) $cache->get($sendAction->cooldownKey($user->id), 0);

            if (! $hasActiveCode && $cooldownUntil <= now()->timestamp) {
                EmailVerificationRequested::dispatch($user);
            }

            $tempToken = app(AuthService::class)->issueTempToken($user, $context);
            throw new EmailNotVerified(meta: [
                'verification_token' => $tempToken,
                'email' => $user->email,
            ]);
        }

        RateLimiter::clear($throttleKey);

        DB::transaction(function () use ($user, $data, $context) {
            $this->loginAttemptAction->execute($data->email, true, $context, null, $user->id);

            $user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => $context->ipAddress,
            ])->save();
        });

        return $user;
    }
}
