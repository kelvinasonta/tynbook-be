<?php

namespace Modules\Subscription\Actions;

use Illuminate\Http\JsonResponse;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Data\CancelSubscriptionData;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use RuntimeException;

class CancelSubscriptionAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, CancelSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        $previousPlan = $this->entitlements->resolveEffectivePlanId($business);
        if ($previousPlan === 'starter') {
            return response()->json([
                'message' => 'Workspace is already on the free Starter plan.',
            ], 422);
        }

        $immediate = $data->immediate;

        try {
            $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $this->gateways->redactError($e->getMessage())], 502);
        }

        $this->audit->log($updatedBusiness, $actor, 'subscription.cancelled', $updatedBusiness, [
            'from' => $previousPlan,
            'to' => 'starter',
            'immediate' => $immediate,
            'reason' => $data->reason,
            'plan_renews_at' => $updatedBusiness->plan_renews_at?->toIso8601String(),
        ], $ipAddress);

        \Modules\Subscription\Events\SubscriptionCancelledEvent::dispatch($updatedBusiness, $previousPlan);

        return response()->json([
            'status' => $immediate ? 'cancelled_immediately' : 'cancelled_at_period_end',
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
        ]);
    }
}
