<?php

namespace Modules\Subscription\Services;

use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Subscription\Services\EntitlementService;
use Modules\Payments\Services\PaystackService;
use Illuminate\Database\Eloquent\Collection;

class BillingService
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Business $business): array
    {
        return [
            'plans' => array_values($this->entitlements->plans()),
            'usage' => $this->entitlements->usageSummary($business),
            'paystack_configured' => $this->paystack->isConfigured(),
            'active_payment_provider' => $this->gateways->activeProviderKey(),
            'payment_providers' => $this->gateways->availableProviders(),
            'subscription_payments' => $business->subscriptionPayments()
                ->latest()
                ->limit(20)
                ->get(),
        ];
    }

    /**
     * @return Collection<int, AuditLog>
     */
    public function auditLogs(Business $business): Collection
    {
        return AuditLog::where('business_id', $business->id)
            ->with('user:id,uuid,name,email')
            ->latest()
            ->limit(100)
            ->get();
    }
}
