<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Data\RegisterData;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\RegisterRequest;
use Modules\Shared\Exceptions\FeatureDisabledException;
use Modules\Auth\Services\RegisterService;
use Modules\Shared\Services\PermissionCatalog;
use Modules\Workspace\Http\Resources\BusinessResource;
use Illuminate\Http\JsonResponse;
use Modules\Shared\Services\FeatureFlagService;

class RegisterController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly RegisterService $registerService,
    ) {}

    public function __invoke(RegisterRequest $request, FeatureFlagService $featureFlags): JsonResponse
    {

        // Feature Flag
        if (! $featureFlags->isEnabled('auth_register')) {
            throw new FeatureDisabledException('Registration is temporarily disabled.');
        }

        $request->merge(['email' => strtolower(trim((string) $request->input('email', '')))]);

        $validatedData = RegisterData::fromArray($request->validated());

        [$user, $business, $token] = $this->registerService->execute($validatedData);

        return response()->json([
            'token' => $token,
            'user' => new UserResource($user),
            'business' => new BusinessResource($business),
            'role' => 'owner',
            'permissions' => PermissionCatalog::allKeys(),
            'organizations' => $this->userOrganizationsPayload($user, $business),
        ], 201);
    }
}
