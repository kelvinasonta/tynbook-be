<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Models\User;

class UpdatePasswordAction
{
    public function __construct(
        private readonly RevokeUserSessionsAction $revokeSessions,
    ) {}

    public function execute(
        User $user,
        string $newPassword,
        bool $revokeOtherSessions = true,
        ?int $currentTokenId = null,
        ?string $currentSessionId = null,
    ): void {
        DB::transaction(function () use ($user, $newPassword, $revokeOtherSessions, $currentTokenId, $currentSessionId): void {
            $user->update(['password' => Hash::make($newPassword)]);

            if ($revokeOtherSessions) {
                $this->revokeSessions->revokeOtherTokens($user, $currentTokenId, $currentSessionId);
            }
        });
    }
}
