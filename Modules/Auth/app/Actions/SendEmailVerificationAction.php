<?php

namespace Modules\Auth\Actions;

use Modules\Notifications\Mail\EmailVerificationMail;
use Modules\Auth\Models\User;
use Modules\Shared\Services\CacheService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class SendEmailVerificationAction
{
    public const TTL_MINUTES = 30;
    public const RESEND_COOLDOWN_MINUTES = 15;

    public function __construct(
        private readonly CacheService $cache,
    ) {}

    public function execute(User $user, ?string $frontendUrl = null): void
    {
        if ($user->hasVerifiedEmail()) {
            return;
        }

        $ttlMinutes = max(1, (int) config('auth.verification_ttl_minutes', self::TTL_MINUTES));
        $cooldownMinutes = max(1, (int) config('auth.verification_resend_cooldown_minutes', self::RESEND_COOLDOWN_MINUTES));

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(64);
        $expiresAt = now()->addMinutes($ttlMinutes);
        $cooldownUntil = now()->addMinutes($cooldownMinutes);

        $this->cache->put($this->cacheKey($user->id), [
            'code_hash' => Hash::make($code),
            'token_hash' => hash('sha256', $token),
            'attempts' => 0,
            'expires_at' => $expiresAt->timestamp,
        ], $expiresAt);

        $this->cache->put(
            $this->cooldownKey($user->id),
            $cooldownUntil->timestamp,
            $cooldownUntil,
        );

        $baseUrl = SecurityHelpers::resolveTrustedFrontendUrl($frontendUrl);
        $verifyUrl = "{$baseUrl}/verify-email?token={$token}&email=" . urlencode($user->email);

        Mail::to($user->email)->queue(new EmailVerificationMail($user, $code, $verifyUrl));
    }

    public function cacheKey(int $userId): string
    {
        return "email_verification:{$userId}";
    }

    public function cooldownKey(int $userId): string
    {
        return "email_verification_cooldown:{$userId}";
    }
}
