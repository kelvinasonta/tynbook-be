<?php

namespace Modules\Subscription\Http\Controllers;

use Modules\Subscription\Actions\CancelSubscriptionAction;
use Modules\Subscription\Actions\CheckoutSubscriptionAction;
use Modules\Subscription\Actions\DowngradeSubscriptionAction;
use Modules\Subscription\Actions\SubscribePlanAction;
use Modules\Subscription\Actions\VerifySubscriptionPaymentAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Subscription\Http\Requests\CancelBillingRequest;
use Modules\Subscription\Http\Requests\CheckoutBillingRequest;
use Modules\Subscription\Http\Requests\DowngradeBillingRequest;
use Modules\Subscription\Http\Requests\SubscribeBillingRequest;
use Modules\Subscription\Http\Requests\VerifyBillingRequest;
use Modules\Subscription\Services\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly BillingService $billing,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.view');

        return response()->json($this->billing->overview($business));
    }

    public function checkout(CheckoutBillingRequest $request, CheckoutSubscriptionAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $action->execute($business, $request->user(), $request->validated(), $request->ip());
    }

    public function verify(VerifyBillingRequest $request, VerifySubscriptionPaymentAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $action->execute($business, $request->user(), (string) $request->validated('reference'), $request->ip());
    }

    public function subscribe(SubscribeBillingRequest $request, SubscribePlanAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $action->execute(
            $business,
            $request->user(),
            (string) $request->validated('plan'),
            $request->ip(),
            (string) ($request->validated('billing_cycle') ?? 'monthly')
        );
    }

    public function cancel(CancelBillingRequest $request, CancelSubscriptionAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $action->execute($business, $request->user(), $request->validated(), $request->ip());
    }

    public function downgrade(DowngradeBillingRequest $request, DowngradeSubscriptionAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $action->execute($business, $request->user(), $request->validated(), $request->ip());
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['team.view', 'settings.view']);

        return response()->json([
            'audit_logs' => $this->billing->auditLogs($business),
        ]);
    }
}
