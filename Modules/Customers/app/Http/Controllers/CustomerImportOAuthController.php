<?php

namespace Modules\Customers\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Customers\Services\ExternalContactSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

    public function connect(Request $request, string $provider): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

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
            $request->input('frontend_url')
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
