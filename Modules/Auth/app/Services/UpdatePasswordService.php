<?php

namespace Modules\Auth\Services;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Auth\Actions\UpdatePasswordAction;
use Modules\Auth\Data\UpdatePasswordData;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Auth\Exceptions\SameAsOldPasswordException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\DateHelpers;
use Throwable;

class UpdatePasswordService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly UpdatePasswordAction $updatePassword,
    ) {}

    public function handle(User $user, UpdatePasswordData $data): void
    {
        if ($user->password && ! Hash::check((string) ($data->currentPassword ?? ''), $user->password)) {
            $this->logPasswordChange($user, 'failed', $data->ipAddress, $data->userAgent, 'invalid_current_password');

            throw new InvalidArgumentException('Current password is incorrect.');
        }

        if ($user->password && Hash::check($data->password, (string) $user->password)) {
            $this->logPasswordChange($user, 'failed', $data->ipAddress, $data->userAgent, 'same_as_old_password');

            throw new SameAsOldPasswordException(field: 'password');
        }

        $this->updatePassword->execute(
            $user,
            $data->password,
            $data->revokeOtherSessions,
            $data->currentTokenId,
        );

        $this->logPasswordChange($user, 'succeeded', $data->ipAddress, $data->userAgent);

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            PasswordChangedEvent::dispatch(
                $user,
                DateHelpers::formatUtcTimestamp(),
                (string) ($data->ipAddress ?? 'unknown'),
                $frontendBase.'/forgot-password',
            );
        } catch (Throwable $e) {
            Log::warning('Password change confirmation event dispatch failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function logPasswordChange(
        User $user,
        string $outcome,
        ?string $ipAddress,
        ?string $userAgent,
        ?string $reason = null,
    ): void {
        $action = "auth.password_change.{$outcome}";
        $metadata = array_filter([
            'outcome' => $outcome,
            'successful' => $outcome === 'succeeded',
            'failure_reason' => $reason,
            'user_agent' => $userAgent ? Str::limit($userAgent, 512, '') : null,
        ], static fn (mixed $value): bool => $value !== null);

        try {
            $this->auditLogger->log(null, $user, $action, $user, $metadata, $ipAddress);
        } catch (Throwable $e) {
            Log::warning('Failed to persist password change audit log', [
                'action' => $action,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
