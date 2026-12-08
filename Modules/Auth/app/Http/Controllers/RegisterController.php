<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Data\RegisterData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\RegisterRequest;
use Modules\Auth\Services\RegisterService;
use Modules\Shared\Services\PermissionCatalog;
use Illuminate\Http\JsonResponse;

class RegisterController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly RegisterService $registerService,
    ) {}

    public function __invoke(RegisterRequest $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email', '')))]);

        $validatedData = RegisterData::fromArray($request->validated());

        [$user, $business, $token] = $this->registerService->execute($validatedData);

        return response()->json([
            'token' => $token,
            'user' => $user,
            'business' => $business,
            'role' => 'owner',
            'permissions' => PermissionCatalog::allKeys(),
            'organizations' => $this->userOrganizationsPayload($user, $business),
        ], 201);
    }
}
