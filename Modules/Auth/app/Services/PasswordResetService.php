<?php

namespace Modules\Auth\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Notifications\Mail\PasswordChangedMail;
use Modules\Notifications\Mail\PasswordResetMail;
use Throwable;

class PasswordResetService
{
    public const TOKEN_TTL_MINUTES = 60;
    private const MAX_RESET_ATTEMPTS = 5;

    public function sendResetLink(string $email): void
    {
        $normalized = strtolower(trim($email));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$normalized])->first();

        // Silently succeed when email is not found to prevent account enumeration
        if (! $user) {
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
        $resetUrl = $frontendBase.'/reset-password?token='.urlencode($plainToken).'&email='.urlencode($user->email);

        Mail::to($user->email)->queue(new PasswordResetMail($user, $displayCode, $resetUrl));
    }

    public function resetPassword(string $email, string $token, string $newPassword, ?string $ipAddress = null): void
    {
        $normalized = strtolower(trim($email));
        $ipKey = 'password_reset:' . sha1($normalized . '|' . ($ipAddress ?? 'unknown'));
        $tokenKey = 'password_reset_token:' . sha1($normalized);

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_RESET_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'token' => ['Too many invalid password reset attempts. Please try again later.'],
            ]);
        }

        $record = DB::table('password_reset_tokens')
            ->where('email', $normalized)
            ->first();

        if (! $record) {
            RateLimiter::hit($ipKey, 900);
            throw ValidationException::withMessages([
                'token' => ['This password reset link is invalid or has already been used.'],
            ]);
        }

        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->lt(now()->subMinutes(self::TOKEN_TTL_MINUTES))) {
            DB::table('password_reset_tokens')->where('email', $normalized)->delete();

            throw ValidationException::withMessages([
                'token' => ['This password reset link has expired. Please request a new one.'],
            ]);
        }

        if (! Hash::check($token, (string) $record->token)) {
            RateLimiter::hit($ipKey, 900);
            RateLimiter::hit($tokenKey, self::TOKEN_TTL_MINUTES * 60);

            if (RateLimiter::tooManyAttempts($tokenKey, self::MAX_RESET_ATTEMPTS)) {
                DB::table('password_reset_tokens')->where('email', $normalized)->delete();
                RateLimiter::clear($tokenKey);

                throw ValidationException::withMessages([
                    'token' => ['Too many invalid attempts. Please request a new password reset link.'],
                ]);
            }

            throw ValidationException::withMessages([
                'token' => ['This password reset link is invalid or has already been used.'],
            ]);
        }

        RateLimiter::clear($ipKey);
        RateLimiter::clear($tokenKey);

        $user = User::query()->whereRaw('LOWER(email) = ?', [$normalized])->first();
        if (! $user) {
            DB::table('password_reset_tokens')->where('email', $normalized)->delete();

            throw ValidationException::withMessages([
                'email' => ['Unable to locate an account for this email address.'],
            ]);
        }

        DB::transaction(function () use ($user, $newPassword, $normalized): void {
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'remember_token' => Str::random(60),
            ])->save();

            // Revoke all active API tokens and sessions so compromised sessions are invalidated
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $normalized)->delete();
        });

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            Mail::to($user->email)->queue(new PasswordChangedMail(
                $user,
                now()->utc()->format('M j, Y \a\t H:i \U\T\C'),
                $ipAddress ?: 'unknown',
                $frontendBase.'/forgot-password',
            ));
        } catch (Throwable $e) {
            Log::warning('Password reset confirmation email failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
