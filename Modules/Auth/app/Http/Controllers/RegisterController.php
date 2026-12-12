<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Data\RegisterData;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\RegisterRequest;
use Modules\Shared\Exceptions\FeatureDisabledException;
use Modules\Auth\Services\RegisterService;
use Modules\Auth\Services\AuthService;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Http\Resources\BusinessResource;
use Illuminate\Http\JsonResponse;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Shared\Data\RequestContextData;

class RegisterController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly RegisterService $registerService,
        private readonly AuthService $authService,
    ) {}

    public function __invoke(RegisterRequest $request, FeatureFlagService $featureFlags): JsonResponse
    {

        // Feature Flag
        if (! $featureFlags->isEnabled('auth_register')) {
            throw new FeatureDisabledException('Registration is temporarily disabled.');
        }

        $validatedData = RegisterData::fromArray($request->validated());

        $context = RequestContextData::fromRequest($request);

        [$user, $business] = $this->registerService->execute($validatedData);

        return response()->json([
            'requires_verification' => true,
            'verification_token' => $this->authService->issueTempToken($user, $context),
            'message' => 'Registration successful. Please verify your email to continue.',
            'user' => new UserResource($user),
            'business' => new BusinessResource($business),
            'role' => 'owner',
            'permissions' => PermissionCatalog::allKeys(),
            'organizations' => $this->userOrganizationsPayload($user, $business),
        ], 201);
    }
}
