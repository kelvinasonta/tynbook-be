<?php

namespace Modules\Auth\Services;

use Illuminate\Support\Facades\Log;
use Modules\Auth\Actions\FindUserAction;
use Modules\Auth\Actions\SendEmailVerificationAction;
use Modules\Auth\Actions\VerifyEmailAction;
use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Events\EmailVerificationRequested;
use Modules\Auth\Exceptions\VerificationResendCooldown;
use Modules\Auth\Models\User;
use Modules\Shared\Services\CacheService;
use Throwable;

class EmailVerificationService
{
    public function __construct(
        private readonly VerifyEmailAction $verifyAction,
        private readonly SendEmailVerificationAction $sendAction,
        private readonly FindUserAction $findUser,
        private readonly CacheService $cache,
    ) {}

    public function sendForRegistration(User $user, ?string $frontendUrl = null): void
    {
        try {
            EmailVerificationRequested::dispatch($user, $frontendUrl);
        } catch (Throwable $e) {
            Log::warning("Email verification dispatch failed for user {$user->id}: {$e->getMessage()}");
        }
    }

    public function resend(string $email, ?string $frontendUrl = null): void
    {
        $user = $this->findUser->byEmail($email);

        if (! $user || $user->hasVerifiedEmail()) {
            return;
        }

        $cooldownUntil = (int) $this->cache->get($this->sendAction->cooldownKey($user->id), 0);
        if ($cooldownUntil > now()->timestamp) {
            throw new VerificationResendCooldown($cooldownUntil - now()->timestamp);
        }

        EmailVerificationRequested::dispatch($user, $frontendUrl);
    }

    public function verify(VerifyEmailData $data): User
    {
        return $this->verifyAction->execute($data);
    }
}
