<?php

namespace Modules\Auth\Actions;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Exceptions\AccountNotFoundException;
use Modules\Auth\Exceptions\ExpiredPasswordResetTokenException;
use Modules\Auth\Exceptions\InvalidPasswordResetTokenException;
use Modules\Auth\Exceptions\SameAsOldPasswordException;
use Modules\Auth\Exceptions\TooManyPasswordResetAttemptsException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\RateLimitService;

class ValidatePasswordResetTokenAction
{
    public const TOKEN_TTL_MINUTES = 60;
    private const MAX_RESET_ATTEMPTS = 5;

    public function __construct(
        private readonly RateLimitService $rateLimiter,
        private readonly PasswordResetAttemptAction $attemptLogger,
    ) {}

    public function execute(
        string $email,
        string $token,
        string $newPassword,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): User {
        $emailHash = sha1($email);
        $ipKey = $this->rateLimiter->key('password_reset', $email, $ipAddress ?? 'unknown');
        $tokenKey = $this->rateLimiter->key('password_reset_token', $email);

        if ($this->rateLimiter->tooManyAttempts($ipKey, self::MAX_RESET_ATTEMPTS)) {
            $this->attemptLogger->execute('reset', 'rate_limited', $emailHash, $ipAddress, $userAgent, reason: 'too_many_ip_attempts');

            throw new TooManyPasswordResetAttemptsException(
                'Too many invalid password reset attempts. Please try again later.'
            );
        }

        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (! $record) {
            $this->rateLimiter->hit($ipKey, 900);
            $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'token_not_found');

            throw new InvalidPasswordResetTokenException();
        }

        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->lt(now()->subMinutes(self::TOKEN_TTL_MINUTES))) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'token_expired');

            throw new ExpiredPasswordResetTokenException();
        }

        if (! Hash::check($token, (string) $record->token)) {
            $this->rateLimiter->hit($ipKey, 900);
            $this->rateLimiter->hit($tokenKey, self::TOKEN_TTL_MINUTES * 60);

            if ($this->rateLimiter->tooManyAttempts($tokenKey, self::MAX_RESET_ATTEMPTS)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                $this->rateLimiter->clear($tokenKey);
                $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'too_many_token_attempts');

                throw new TooManyPasswordResetAttemptsException();
            }

            $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'invalid_token');

            throw new InvalidPasswordResetTokenException();
        }

        $this->rateLimiter->clear($ipKey);
        $this->rateLimiter->clear($tokenKey);

        $user = User::where('email', $email)->first();
        if (! $user) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, reason: 'user_not_found');

            throw new AccountNotFoundException();
        }

        if ($user->password && Hash::check($newPassword, (string) $user->password)) {
            $this->attemptLogger->execute('reset', 'failed', $emailHash, $ipAddress, $userAgent, $user, 'same_as_old_password');

            throw new SameAsOldPasswordException(field: 'password');
        }

        return $user;
    }
}
