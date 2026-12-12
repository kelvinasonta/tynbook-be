<?php

namespace Modules\Auth\Services;

use Modules\Auth\Actions\CreateUserAction;
use Modules\Auth\Data\RegisterData;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class RegisterService
{
    public function __construct(
        private readonly CreateUserAction $createUserAction,
        private readonly TenantDatabaseManager $tenancy,
        private readonly EmailVerificationService $emailVerificationService,
    ) {}

    /**
     * @return array{0: User, 1: Business}
     */
    public function execute(RegisterData $data, ?string $frontendUrl = null): array
    {
        [$user, $business] = $this->createUserAction->execute($data);

        $business = $this->tenancy->provision($business);
        $this->emailVerificationService->sendForRegistration($user, $frontendUrl);

        return [$user, $business];
    }
}
