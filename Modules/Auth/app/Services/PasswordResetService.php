<?php

namespace Modules\Auth\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Auth\Events\ForgotPasswordEvent;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Auth\Exceptions\AccountNotFoundException;
use Modules\Auth\Exceptions\SameAsOldPasswordException;
use Modules\Auth\Exceptions\ExpiredPasswordResetTokenException;
use Modules\Auth\Exceptions\InvalidPasswordResetTokenException;
use Modules\Auth\Exceptions\TooManyPasswordResetAttemptsException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\RateLimitService;
use Throwable;

class PasswordResetService
{
    public const TOKEN_TTL_MINUTES = 60;
    private const MAX_RESET_ATTEMPTS = 5;
    private const SEND_COOLDOWN_SECONDS = 60;
    private const MAX_SEND_ATTEMPTS_PER_WINDOW = 3;
    private const SEND_WINDOW_SECONDS = 900;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly RateLimitService $rateLimiter,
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
            $this->logAttempt('request', 'rate_limited', $emailHash, $ipAddress, $userAgent);

            return;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user) {
            $this->logAttempt('request', 'user_not_found', $emailHash, $ipAddress, $userAgent);

            return;
        }

        $plainToken = Str::random(64);
        $displayCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => strtolower($user->email)],
            [
                'token' => Hash::make($plainToken),
                'created_at' => now(),
            ]
        );

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $resetUrl = $frontendBase . '/reset-password?token=' . urlencode($plainToken) . '&email=' . urlencode($user->email);

        try {
            ForgotPasswordEvent::dispatch($user, $displayCode, $resetUrl);
            $this->logAttempt('request', 'dispatched', $emailHash, $ipAddress, $userAgent, $user);
        } catch (Throwable $e) {
            $this->logAttempt('request', 'dispatch_failed', $emailHash, $ipAddress, $userAgent, $user, $e->getMessage());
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
        $emailHash = sha1($email);
        $ipKey = $this->rateLimiter->key('password_reset', $email, $ipAddress ?? 'unknown');
        $tokenKey = $this->rateLimiter->key('password_reset_token', $email);

        if ($this->rateLimiter->tooManyAttempts($ipKey, self::MAX_RESET_ATTEMPTS)) {
            $this->logAttempt('reset', 'rate_limited', $emailHash, $ipAddress, $userAgent, reason: 'too_many_ip_attempts');

            throw new TooManyPasswordResetAttemptsException(
                'Too many invalid password reset attempts. Please try again later.'
            );
        }

        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (! $record) {
            $this->rateLimiter->hit($ipKey, 900);
            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'token_not_found');

            throw new InvalidPasswordResetTokenException();
        }

        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->lt(now()->subMinutes(self::TOKEN_TTL_MINUTES))) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'token_expired');

            throw new ExpiredPasswordResetTokenException();
        }

        if (! Hash::check($token, (string) $record->token)) {
            $this->rateLimiter->hit($ipKey, 900);
            $this->rateLimiter->hit($tokenKey, self::TOKEN_TTL_MINUTES * 60);

            if ($this->rateLimiter->tooManyAttempts($tokenKey, self::MAX_RESET_ATTEMPTS)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                $this->rateLimiter->clear($tokenKey);
                $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'too_many_token_attempts');

                throw new TooManyPasswordResetAttemptsException();
            }

            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'invalid_token');

            throw new InvalidPasswordResetTokenException();
        }

        $this->rateLimiter->clear($ipKey);
        $this->rateLimiter->clear($tokenKey);

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'user_not_found');

            throw new AccountNotFoundException();
        }

        if (Hash::check($newPassword, $user->password)) {
            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'password_already_used');

            throw new SameAsOldPasswordException();
        }

        if ($user->password && Hash::check($newPassword, (string) $user->password)) {
            $this->logAttempt('reset', 'failed', $emailHash, $ipAddress, $userAgent, $user, 'same_as_old_password');

            throw new SameAsOldPasswordException(field: 'password');
        }

        DB::transaction(function () use ($user, $newPassword, $email): void {
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'remember_token' => Str::random(60),
            ])->save();

            // Revoke all active API tokens and sessions so compromised sessions are invalidated
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        });

        $this->logAttempt('reset', 'succeeded', $emailHash, $ipAddress, $userAgent, $user);

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            PasswordChangedEvent::dispatch(
                $user,
                now()->utc()->format('M j, Y \a\t H:i \U\T\C'),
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

    /**
     * Log password reset link requests and reset attempts without recording raw email or token PII.
     */
    private function logAttempt(
        string $stage,
        string $outcome,
        string $emailHash,
        ?string $ipAddress,
        ?string $userAgent = null,
        ?User $user = null,
        ?string $reason = null,
    ): void {
        $successful = in_array($outcome, ['dispatched', 'succeeded'], true);
        $action = "auth.password_reset.{$stage}.{$outcome}";

        $metadata = array_filter([
            'stage' => $stage,
            'outcome' => $outcome,
            'successful' => $successful,
            'email_hash' => $emailHash,
            'failure_reason' => $successful ? null : Str::limit($reason ?? $outcome, 64, ''),
            'user_agent' => $userAgent ? Str::limit($userAgent, 512, '') : null,
        ], static fn(mixed $value): bool => $value !== null);

        try {
            $this->auditLogger->log(
                null,
                $user,
                $action,
                $user,
                $metadata,
                $ipAddress ? Str::limit($ipAddress, 45, '') : null,
            );
        } catch (Throwable $e) {
            Log::warning('Failed to persist password reset audit log', [
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }

        $context = array_filter([
            'stage' => $stage,
            'outcome' => $outcome,
            'email_hash' => $emailHash,
            'ip' => $ipAddress ?? 'unknown',
            'user_id' => $user?->id,
            'reason' => $reason,
        ], static fn(mixed $value): bool => $value !== null);

        if (in_array($outcome, ['failed', 'rate_limited', 'dispatch_failed'], true)) {
            Log::warning('Password reset attempt', $context);

            return;
        }

        Log::info('Password reset attempt', $context);
    }
}
