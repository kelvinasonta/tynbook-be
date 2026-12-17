<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteAccountAction
{
    public function __construct(
        private readonly RevokeUserSessionsAction $revokeSessions,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(User $user, ?string $ipAddress = null): void
    {
        DB::transaction(function () use ($user, $ipAddress): void {
            $this->auditLogger->log(null, $user, 'auth.account.deleted', $user, [], $ipAddress);
            $this->revokeSessions->revokeAll($user);
            $user->delete();
        });
    }
}
