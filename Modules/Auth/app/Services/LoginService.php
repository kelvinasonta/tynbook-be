<?php

namespace Modules\Auth\Services;

use Modules\Auth\Actions\LoginAction;
use Modules\Auth\Actions\SetActiveBusinessAction;
use Modules\Auth\Data\LoginData;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Auth\Models\User;

class LoginService
{
    public function __construct(
        private readonly LoginAction $loginAction,
        private readonly SetActiveBusinessAction $setActiveBusiness,
        private readonly AuditLogger $auditLogger,
        private readonly FeatureFlagService $featureFlags,
    ) {}

    public function handle(LoginData $data, RequestContextData $context): array
    {
        $user = $this->loginAction->execute($data, $context);

        $active = $user->activeBusiness();

        if ($active && $user->active_business_id === null) {
            $this->setActiveBusiness->execute($user, $active);
        }

        if ($active && $active->status === 'active') {
            app(TenantDatabaseManager::class)->ensureProvisioned($active);
        }

        $this->auditLogger->log(
            business: $active,
            user: $user,
            action: 'auth.login',
            subject: $user,
            metadata: [
                'summary' => $active
                    ? "{$user->name} signed in to {$active->name}."
                    : "{$user->name} signed in.",
                'user_agent' => $context->userAgent,
            ],
            ipAddress: $context->ipAddress,
        );

        return [
            'user' => $user,
            'business' => $active,
            'features' => $this->featureFlags->all(),
        ];
    }
}
