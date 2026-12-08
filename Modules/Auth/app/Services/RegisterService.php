<?php

namespace Modules\Auth\Services;

use Modules\Auth\Data\RegisterData;
use Modules\Auth\Actions\CreateUserAction;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\Log;

class RegisterService
{

    public function __construct(
        private readonly CreateUserAction $createUserAction,
        private readonly TenantDatabaseManager $tenancy,
        private readonly EmailVerificationService $emailVerificationService,
    ) {}

    public function execute(RegisterData $data): array
    {
        try {
            [$user, $business] = $this->createUserAction->execute($data);

            $business = $this->tenancy->provision($business);
            $token = $user->createToken('spa-token')->plainTextToken;

            $this->emailVerificationService->sendForRegistration($user);

            return [$user, $business, $token];
        } catch (\Exception $e) {
            Log::error("Registration error: {$e->getMessage()}");
            throw $e;
        }
    }
}
