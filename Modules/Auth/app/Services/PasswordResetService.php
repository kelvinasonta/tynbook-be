<?php

namespace Modules\Auth\Services;

use Illuminate\Support\Facades\Log;
use Modules\Auth\Actions\CreatePasswordResetTokenAction;
use Modules\Auth\Actions\FindUserAction;
use Modules\Auth\Actions\PasswordResetAttemptAction;
use Modules\Auth\Actions\ResetUserPasswordAction;
use Modules\Auth\Actions\ValidatePasswordResetTokenAction;
use Modules\Auth\Events\ForgotPasswordEvent;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Shared\Services\RateLimitService;
use Modules\Shared\Support\DateHelpers;
use Throwable;

class PasswordResetService
{
    public const TOKEN_TTL_MINUTES = ValidatePasswordResetTokenAction::TOKEN_TTL_MINUTES;
    private const SEND_COOLDOWN_SECONDS = 60;
    private const MAX_SEND_ATTEMPTS_PER_WINDOW = 3;
    private const SEND_WINDOW_SECONDS = 900;

    public function __construct(
        private readonly RateLimitService $rateLimiter,
        private readonly FindUserAction $findUser,
        private readonly CreatePasswordResetTokenAction $createTokenAction,
        private readonly ValidatePasswordResetTokenAction $validateTokenAction,
        private readonly ResetUserPasswordAction $resetUserPasswordAction,
        private readonly PasswordResetAttemptAction $attemptLogger,
    ) {}

    public function sendResetLink(string $email, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        $emailHash = sha1($email);

        // Silently drop rapid retries or windowed bursts to protect active tokens and prevent inbox bombing
        $allowed = $this->rateLimiter->attemptAll([
            [
                'key' => $this->rateLimiter->key('password_reset_cooldown', $email),
                'max' => 1,
                'decay' => self::SEND_COOLDOWN_SECONDS,
            ],
            [
                'key' => $this->rateLimiter->key('password_reset_send', $email),
                'max' => self::MAX_SEND_ATTEMPTS_PER_WINDOW,
                'decay' => self::SEND_WINDOW_SECONDS,
            ],
        ]);

        if (! $allowed) {
            $this->attemptLogger->execute('request', 'rate_limited', $emailHash, $ipAddress, $userAgent);

            return;
        }

        $user = $this->findUser->byEmail($email);
        if (! $user) {
            $this->attemptLogger->execute('request', 'user_not_found', $emailHash, $ipAddress, $userAgent);

            return;
        }

        $tokenPayload = $this->createTokenAction->execute($user);

        try {
            ForgotPasswordEvent::dispatch($user, $tokenPayload['display_code'], $tokenPayload['reset_url']);
            $this->attemptLogger->execute('request', 'dispatched', $emailHash, $ipAddress, $userAgent, $user);
        } catch (Throwable $e) {
            $this->attemptLogger->execute('request', 'dispatch_failed', $emailHash, $ipAddress, $userAgent, $user, $e->getMessage());
        }
    }

    public function resetPassword(
        string $email,
        string $token,
        string $newPassword,
        ?object $context = null,
    ): void {
        $ipAddress = $context?->ipAddress ?? null;
        $userAgent = $context?->userAgent ?? null;

        $user = $this->validateTokenAction->execute($email, $token, $newPassword, $ipAddress, $userAgent);
        $this->resetUserPasswordAction->execute($user, $newPassword, $email);

        $this->attemptLogger->execute('reset', 'succeeded', sha1($email), $ipAddress, $userAgent, $user);

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            PasswordChangedEvent::dispatch(
                $user,
                DateHelpers::formatUtcTimestamp(),
                $ipAddress ?: 'unknown',
                $frontendBase . '/forgot-password',
            );
        } catch (Throwable $e) {
            Log::warning('Password reset confirmation event dispatch failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
