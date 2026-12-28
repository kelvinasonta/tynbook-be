<?php

namespace Modules\Workspace\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Customers\Models\Customer;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Workspace\Services\RoleService;

class LedgerInsightsController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly LedgerIntelligenceService $ledgerIntelligence,
        private readonly RoleService $roles,
    ) {}

    public function insights(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, [
            'dashboard.view',
            'invoices.view',
            'payments.view',
            'reports.view',
        ]);

        $permissions = $this->roles->effectivePermissions($business, $request->user());

        return response()->json([
            'snapshot' => $this->ledgerIntelligence->getReceivablesSnapshot($business),
            'insights' => $this->ledgerIntelligence->getProactiveInsights($business, $permissions),
            'signals' => $this->ledgerIntelligence->evaluateAutomationSignals($business),
        ]);
    }

    public function customerRisk(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, [
            'customers.view',
            'invoices.view',
            'reports.view',
        ]);

        if ((int) $customer->business_id !== (int) $business->id) {
            abort(404);
        }

        return response()->json([
            'risk' => $this->ledgerIntelligence->getCustomerRiskSummary($business, (int) $customer->id),
        ]);
    }
}
