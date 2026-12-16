<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Actions\RevokeUserSessionsAction;
use Modules\Auth\Actions\SetActiveBusinessAction;
use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Http\Requests\ResendVerificationRequest;
use Modules\Auth\Http\Requests\VerifyEmailRequest;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Services\EmailVerificationService;
use Modules\Shared\Data\RequestContextData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\RoleService;

class EmailVerificationController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly EmailVerificationService $emailVerificationService,
        private readonly AuthService $authService,
    ) {}

    public function verify(
        VerifyEmailRequest $request,
        RoleService $roleService,
        FeatureFlagService $featureFlags,
        RevokeUserSessionsAction $revokeSessions,
        SetActiveBusinessAction $setActiveBusiness,
    ): JsonResponse {
        $data = VerifyEmailData::fromArray($request->validated());
        $user = $this->emailVerificationService->verify($data);

        // Revoke temporary verification tokens and issue a full SPA token
        $revokeSessions->revokeTokensByPrefix($user, 'verify-email-token');

        $context = RequestContextData::fromRequest($request);
        $active = $user->activeBusiness();

        if ($active && $user->active_business_id === null) {
            $setActiveBusiness->execute($user, $active);
        }
        if ($active && $active->status === 'active') {
            app(TenantDatabaseManager::class)->ensureProvisioned($active);
        }

        return response()->json([
            'message' => 'Email verified successfully.',
            'token' => $this->authService->issueToken($user, $context),
            'user' => new UserResource($user->fresh()),
            'business' => $active ? new BusinessResource($active) : null,
            'role' => $active ? $user->roleInBusiness($active) : null,
            'features' => $featureFlags->all(),
            'permissions' => $active ? $roleService->effectivePermissions($active, $user) : [],
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $user = auth('sanctum')->user();

        return response()->json([
            'verified' => (bool) $user?->hasVerifiedEmail(),
        ]);
    }

    public function resend(ResendVerificationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->emailVerificationService->resend(
            $validated['email'],
            $validated['frontend_url'] ?? null,
        );

        return response()->json([
            'message' => 'If an unverified account exists for that email, a verification link has been sent.',
        ]);
    }
}
