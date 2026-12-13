<?php

namespace Modules\Subscription\Actions;

use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Payments\Services\PaystackService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class CancelSubscriptionAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): JsonResponse
    {
        $previousPlan = $this->entitlements->resolveEffectivePlanId($business);
        if ($previousPlan === 'starter') {
            return response()->json([
                'message' => 'Workspace is already on the free Starter plan.',
            ], 422);
        }

        $immediate = (bool) ($validated['immediate'] ?? false);

        try {
            $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $this->audit->log($updatedBusiness, $actor, 'subscription.cancelled', $updatedBusiness, [
            'from' => $previousPlan,
            'to' => 'starter',
            'immediate' => $immediate,
            'reason' => $validated['reason'] ?? null,
            'plan_renews_at' => $updatedBusiness->plan_renews_at?->toIso8601String(),
        ], $ipAddress);

        return response()->json([
            'status' => $immediate ? 'cancelled_immediately' : 'cancelled_at_period_end',
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
        ]);
    }
}
