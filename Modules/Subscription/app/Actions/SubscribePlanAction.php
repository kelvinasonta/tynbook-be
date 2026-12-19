<?php

namespace Modules\Subscription\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Data\SubscribePlanData;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;

class SubscribePlanAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        User $actor,
        SubscribePlanData $data,
        ?string $ipAddress = null,
    ): JsonResponse {
        $normalizedPlan = $this->entitlements->normalizePlanId($data->plan);
        $cycle = $data->billing_cycle;
        $activeGateway = $this->gateways->resolve();

        if ($normalizedPlan !== 'starter' && ($this->paystack->isConfigured() || $activeGateway->isConfigured())) {
            return response()->json([
                'message' => "Use {$activeGateway->label()} checkout to activate paid plans.",
            ], 422);
        }

        if ($normalizedPlan !== 'starter' && ! app()->environment(['local', 'testing']) && ! config('billing.allow_sandbox', false)) {
            return response()->json([
                'message' => 'Sandbox plan activation is disabled in production.',
            ], 503);
        }

        $previous = $business->plan;

        if ($normalizedPlan === 'starter') {
            try {
                $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', true);
            } catch (\RuntimeException $e) {
                abort(502, $e->getMessage());
            }

            $this->audit->log($updatedBusiness, $actor, 'subscription.changed', $updatedBusiness, [
                'from' => $previous,
                'to' => 'starter',
                'mode' => 'immediate',
            ], $ipAddress);

            return response()->json([
                'business' => new BusinessResource($updatedBusiness),
                'usage' => $this->entitlements->usageSummary($updatedBusiness),
            ]);
        }

        $planConfig = $this->entitlements->getPlan($normalizedPlan);
        if (! $planConfig) {
            return response()->json(['message' => 'Unknown subscription plan.'], 422);
        }

        $amountKobo = $cycle === 'annual'
            ? (int) ($planConfig['annual_price_kobo'] ?? ($planConfig['price_kobo'] * 10))
            : (int) $planConfig['price_kobo'];

        $subPayment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $actor->id,
            'plan' => $normalizedPlan,
            'billing_period' => $cycle,
            'amount_kobo' => $amountKobo,
            'reference' => 'CNG-SBX-'.$business->id.'-'.strtoupper(Str::random(10)),
            'provider' => 'sandbox',
            'status' => SubscriptionPayment::STATUS_PENDING,
            'metadata' => ['mode' => 'sandbox', 'via' => 'subscribe', 'billing_cycle' => $cycle],
        ]);

        $updatedBusiness = $this->paystack->activateSubscriptionPayment($subPayment);
        if ($updatedBusiness->owner) {
            $this->entitlements->syncOwnerWorkspaces($updatedBusiness->owner, $normalizedPlan);
        }

        $this->audit->log($updatedBusiness, $actor, 'subscription.changed', $updatedBusiness, [
            'from' => $previous,
            'to' => $normalizedPlan,
            'billing_cycle' => $cycle,
            'mode' => 'sandbox',
        ], $ipAddress);

        return response()->json([
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
        ]);
    }
}
