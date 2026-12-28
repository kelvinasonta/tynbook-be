<?php

namespace Modules\Subscription\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Models\AuditLog;
use Modules\Subscription\Actions\CancelSubscriptionAction;
use Modules\Subscription\Actions\CheckoutSubscriptionAction;
use Modules\Subscription\Actions\DowngradeSubscriptionAction;
use Modules\Subscription\Actions\GetBillingOverviewAction;
use Modules\Subscription\Actions\QueryBillingAuditLogsAction;
use Modules\Subscription\Actions\SubscribePlanAction;
use Modules\Subscription\Actions\VerifySubscriptionPaymentAction;
use Modules\Subscription\Data\CancelSubscriptionData;
use Modules\Subscription\Data\CheckoutSubscriptionData;
use Modules\Subscription\Data\DowngradeSubscriptionData;
use Modules\Subscription\Data\SubscribePlanData;
use Modules\Subscription\Data\VerifySubscriptionData;
use Modules\Workspace\Models\Business;

class BillingService
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly GetBillingOverviewAction $getOverview,
        private readonly QueryBillingAuditLogsAction $queryAuditLogs,
        private readonly CheckoutSubscriptionAction $checkoutAction,
        private readonly VerifySubscriptionPaymentAction $verifyAction,
        private readonly SubscribePlanAction $subscribeAction,
        private readonly CancelSubscriptionAction $cancelAction,
        private readonly DowngradeSubscriptionAction $downgradeAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Business $business): array
    {
        $business = $this->verifyAction->reconcileRecentPending($business);

        return [
            'plans' => array_values($this->entitlements->plans()),
            'usage' => $this->entitlements->usageSummary($business),
            'paystack_configured' => $this->paystack->isConfigured(),
            'active_payment_provider' => $this->gateways->activeProviderKey(),
            'payment_providers' => $this->gateways->availableProviders(),
            'subscription_payments' => $this->getOverview->execute($business),
        ];
    }

    public function checkout(Business $business, User $actor, CheckoutSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        return $this->checkoutAction->execute($business, $actor, $data, $ipAddress);
    }

    public function verify(Business $business, User $actor, VerifySubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        return $this->verifyAction->execute($business, $actor, $data, $ipAddress);
    }

    public function subscribe(Business $business, User $actor, SubscribePlanData $data, ?string $ipAddress = null): JsonResponse
    {
        return $this->subscribeAction->execute($business, $actor, $data, $ipAddress);
    }

    public function cancel(Business $business, User $actor, CancelSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        return $this->cancelAction->execute($business, $actor, $data, $ipAddress);
    }

    public function downgrade(Business $business, User $actor, DowngradeSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        return $this->downgradeAction->execute($business, $actor, $data, $ipAddress);
    }

    /**
     * @return Collection<int, AuditLog>
     */
    public function auditLogs(Business $business): Collection
    {
        return $this->queryAuditLogs->execute($business);
    }
}
