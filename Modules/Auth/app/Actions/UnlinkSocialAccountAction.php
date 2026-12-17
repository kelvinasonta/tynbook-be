<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UnlinkSocialAccountAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(User $user, ?string $ipAddress = null): User
    {
        $previousProvider = (string) $user->oauth_provider;

        $user->forceFill([
            'oauth_provider' => null,
            'oauth_provider_id' => null,
        ])->save();

        $this->auditLogger->log(null, $user, 'auth.oauth.unlinked', $user, [
            'provider' => $previousProvider,
        ], $ipAddress);

        return $user->fresh();
    }
}
