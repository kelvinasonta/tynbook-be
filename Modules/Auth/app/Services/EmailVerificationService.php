<?php

namespace Modules\Auth\Services;

use Modules\Auth\Actions\SendEmailVerificationAction;
use Modules\Auth\Actions\VerifyEmailAction;
use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmailVerificationService
{
    public function __construct(
        private readonly SendEmailVerificationAction $sendAction,
        private readonly VerifyEmailAction $verifyAction,
    ) {}

    public function sendForRegistration(User $user, ?string $frontendUrl = null): void
    {
        try {
            $this->sendAction->execute($user, $frontendUrl);
        } catch (Throwable $e) {
            Log::warning("Email verification dispatch failed for user {$user->id}: {$e->getMessage()}");
        }
    }

    public function resend(string $email, ?string $frontendUrl = null): void
    {
        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();

        if (! $user || $user->hasVerifiedEmail()) {
            return;
        }

        $this->sendAction->execute($user, $frontendUrl);
    }

    public function verify(VerifyEmailData $data): User
    {
        return $this->verifyAction->execute($data);
    }
}
