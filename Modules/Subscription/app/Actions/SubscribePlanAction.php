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

        if ($normalizedPlan !== 'starter') {
            if ($this->paystack->isConfigured() || $activeGateway->isConfigured()) {
                return response()->json([
                    'message' => "Use {$activeGateway->label()} checkout to activate paid plans.",
                ], 422);
            }

            return response()->json([
                'message' => "{$activeGateway->label()} payment credentials are not configured on the server.",
            ], 503);
        }

        $previous = $business->plan;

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
}
