<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Data\LoginData;
use Modules\Auth\Events\EmailVerificationRequested;
use Modules\Auth\Exceptions\AccountSuspended;
use Modules\Auth\Exceptions\EmailNotVerified;
use Modules\Auth\Exceptions\InvalidCredentials;
use Modules\Auth\Exceptions\TooManyLoginAttempts;
use Modules\Auth\Models\LoginAttempt;
use Modules\Auth\Models\User;
use Modules\Auth\Services\AuthService;
use Modules\Notifications\Mail\NewDeviceLoginMail;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Support\DateHelpers;
use Throwable;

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

        $user = User::where('email', $data->email)->first();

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

        $isNewDeviceOrIp = $this->isUnrecognizedDevice($user, $context);

        DB::transaction(function () use ($user, $data, $context) {
            // Update the parent users row before inserting FK-linked login_attempts to avoid InnoDB S->X deadlocks on concurrent logins.
            $user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => $context->ipAddress,
            ])->save();

            $this->loginAttemptAction->execute($data->email, true, $context, null, $user->id);
        }, 3);

        if ($isNewDeviceOrIp) {
            $this->dispatchNewDeviceAlert($user, $context);
        }

        return $user;
    }

    private function isUnrecognizedDevice(User $user, RequestContextData $context): bool
    {
        if (! Schema::hasTable('login_attempts')) {
            return false;
        }

        $priorSuccesses = LoginAttempt::where('user_id', $user->id)
            ->where('successful', true);

        if (! (clone $priorSuccesses)->exists()) {
            return false;
        }

        $deviceLabel = LoginAttemptAction::formatDeviceLabel((string) ($context->userAgent ?? ''));
        $ip = $context->ipAddress;

        return ! $priorSuccesses
            ->where(function ($query) use ($ip, $deviceLabel): void {
                if ($ip) {
                    $query->where('ip_address', $ip);
                }
                $query->orWhere('device_label', $deviceLabel);
            })
            ->exists();
    }

    private function dispatchNewDeviceAlert(User $user, RequestContextData $context): void
    {
        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            $deviceLabel = LoginAttemptAction::formatDeviceLabel((string) ($context->userAgent ?? ''));

            Mail::to($user->email)->queue(new NewDeviceLoginMail(
                $user,
                $deviceLabel,
                $context->ipAddress ?: 'unknown',
                DateHelpers::formatUtcTimestamp(),
                $frontendBase . '/forgot-password',
            ));
        } catch (Throwable $e) {
            Log::warning('New device login alert failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
