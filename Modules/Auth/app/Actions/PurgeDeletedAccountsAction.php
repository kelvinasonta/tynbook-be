<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class PurgeDeletedAccountsAction
{
    public function __construct(
        private readonly RevokeUserSessionsAction $revokeSessions,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(int $retentionDays = 30): int
    {
        $cutoff = now()->subDays(max(1, $retentionDays));
        $purged = 0;

        User::onlyTrashed()
            ->where('deleted_at', '<=', $cutoff)
            ->where('email', 'not like', 'deleted_%@deleted.local')
            ->chunkById(100, function ($users) use (&$purged): void {
                foreach ($users as $user) {
                    DB::transaction(function () use ($user): void {
                        $this->revokeSessions->revokeAll($user);

                        $user->forceFill([
                            'name' => 'Deleted User',
                            'first_name' => 'Deleted',
                            'last_name' => 'User',
                            'email' => "deleted_{$user->id}_{$user->uuid}@deleted.local",
                            'password' => null,
                            'remember_token' => null,
                            'oauth_provider' => null,
                            'oauth_provider_id' => null,
                            'two_factor_secret' => null,
                            'two_factor_recovery_codes' => null,
                            'two_factor_confirmed_at' => null,
                            'avatar_url' => null,
                            'last_login_ip' => null,
                        ])->save();

                        $this->auditLogger->log(null, null, 'auth.account.purged', $user);
                    });

                    $purged++;
                }
            });

        return $purged;
    }
}
