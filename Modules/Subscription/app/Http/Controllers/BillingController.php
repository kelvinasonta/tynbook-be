<?php

namespace Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Subscription\Data\CancelSubscriptionData;
use Modules\Subscription\Data\CheckoutSubscriptionData;
use Modules\Subscription\Data\DowngradeSubscriptionData;
use Modules\Subscription\Data\SubscribePlanData;
use Modules\Subscription\Data\VerifySubscriptionData;
use Modules\Subscription\Http\Requests\CancelBillingRequest;
use Modules\Subscription\Http\Requests\CheckoutBillingRequest;
use Modules\Subscription\Http\Requests\DowngradeBillingRequest;
use Modules\Subscription\Http\Requests\SubscribeBillingRequest;
use Modules\Subscription\Http\Requests\VerifyBillingRequest;
use Modules\Subscription\Services\BillingService;

class BillingController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly BillingService $billing,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request, true);
        $this->authorizePermission($request, $business, 'billing.view');

        return response()->json($this->billing->overview($business));
    }

    public function checkout(CheckoutBillingRequest $request): JsonResponse
    {
        $business = $this->business($request, true);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $this->billing->checkout(
            $business,
            $request->user(),
            CheckoutSubscriptionData::fromRequest($request->validated()),
            $request->ip()
        );
    }

    public function verify(VerifyBillingRequest $request): JsonResponse
    {
        $business = $this->business($request, true);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $this->billing->verify(
            $business,
            $request->user(),
            VerifySubscriptionData::fromRequest($request->validated()),
            $request->ip()
        );
    }

    public function subscribe(SubscribeBillingRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $this->billing->subscribe(
            $business,
            $request->user(),
            SubscribePlanData::fromRequest($request->validated()),
            $request->ip()
        );
    }

    public function cancel(CancelBillingRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $this->billing->cancel(
            $business,
            $request->user(),
            CancelSubscriptionData::fromRequest($request->validated()),
            $request->ip()
        );
    }

    public function downgrade(DowngradeBillingRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'billing.manage');

        return $this->billing->downgrade(
            $business,
            $request->user(),
            DowngradeSubscriptionData::fromRequest($request->validated()),
            $request->ip()
        );
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $business = $this->business($request, true);
        $this->authorizeAnyPermission($request, $business, ['team.view', 'settings.view']);

        return response()->json([
            'audit_logs' => $this->billing->auditLogs($business),
        ]);
    }
}
