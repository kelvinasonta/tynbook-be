<?php

namespace Modules\Invoicing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Services\CustomerPortalService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

class CustomerPortalController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CustomerPortalService $portal,
    ) {}

    public function portalLink(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.view');

        return response()->json($this->portal->linkPayload($customer));
    }

    public function showPublic(string $token): JsonResponse
    {
        try {
            return response()->json($this->portal->publicPortalPayload($token));
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }
}
