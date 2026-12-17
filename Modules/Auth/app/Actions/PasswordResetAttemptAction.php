<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Throwable;

class PasswordResetAttemptAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Record password reset link requests and reset attempts in audit_logs and application logs without raw PII.
     */
    public function execute(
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
        ], static fn (mixed $value): bool => $value !== null);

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
        ], static fn (mixed $value): bool => $value !== null);

        if (in_array($outcome, ['failed', 'rate_limited', 'dispatch_failed'], true)) {
            Log::warning('Password reset attempt', $context);

            return;
        }

        Log::info('Password reset attempt', $context);
    }
}
