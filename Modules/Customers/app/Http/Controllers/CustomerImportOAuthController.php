<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Customers\Http\Requests\ConnectCustomerImportOAuthRequest;
use Modules\Customers\Services\ExternalContactSyncService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

class CustomerImportOAuthController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ExternalContactSyncService $syncService,
    ) {}

    public function providers(): JsonResponse
    {
        return response()->json([
            'providers' => $this->syncService->availableProviders(),
        ]);
    }

    public function connect(ConnectCustomerImportOAuthRequest $request, string $provider): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        if (! $this->syncService->canImportMore($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.',
            ], 402);
        }

        if (! $this->syncService->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Unsupported contact sync provider.'], 422);
        }

        if (! $this->syncService->isConfigured($provider)) {
            return response()->json([
                'code' => 'provider_not_configured',
                'message' => $this->syncService->missingConfigMessage($provider),
            ], 503);
        }

        $authUrl = $this->syncService->buildAuthorizationUrl(
            $business,
            $request->user(),
            $provider,
            $request->validated('frontend_url')
        );

        return response()->json(['auth_url' => $authUrl]);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $result = $this->syncService->handleCallback(
            $provider,
            (string) $request->query('state', ''),
            (string) $request->query('code', ''),
            $request->filled('error') ? (string) $request->query('error') : null,
        );

        return redirect()->away($result['redirect_url']);
    }
}
