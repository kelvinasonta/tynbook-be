<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Auth\Data\DeleteAccountData;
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

    public function handleRequest(User $user, DeleteAccountData $data): void
    {
        if ($user->password) {
            if ($data->currentPassword === null || $data->currentPassword === '') {
                throw ValidationException::withMessages([
                    'current_password' => ['The current password field is required.'],
                ]);
            }

            if (! Hash::check($data->currentPassword, (string) $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Current password is incorrect.'],
                ]);
            }
        }

        if ($user->ownedBusinesses()->exists()) {
            throw new InvalidArgumentException('Transfer or delete your owned workspaces before closing your account.');
        }

        $this->execute($user, $data->ipAddress);
    }
}
