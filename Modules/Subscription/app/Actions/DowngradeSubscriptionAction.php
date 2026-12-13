<?php

namespace Modules\Subscription\Actions;

use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Payments\Services\PaystackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DowngradeSubscriptionAction
{
    private const PLAN_RANKS = [
        'starter' => 0,
        'growth' => 1,
        'business' => 1,
        'enterprise' => 2,
    ];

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
        $currentPlan = $this->entitlements->resolveEffectivePlanId($business);
        $targetPlan = $this->entitlements->normalizePlanId((string) $validated['plan']);

        if ((self::PLAN_RANKS[$targetPlan] ?? 0) >= (self::PLAN_RANKS[$currentPlan] ?? 0)) {
            return response()->json([
                'message' => 'Target plan must be lower than your current plan.',
            ], 422);
        }

        $immediate = array_key_exists('immediate', $validated)
            ? (bool) $validated['immediate']
            : ! $this->paystack->isConfigured();

        if ($targetPlan === 'starter') {
            try {
                $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }
        } else {
            try {
                $updatedBusiness = DB::transaction(function () use ($business, $targetPlan, $immediate): Business {
                    /** @var Business $locked */
                    $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                    $hasRemote = $this->paystack->isConfigured()
                        && ! empty($locked->paystack_subscription_code)
                        && ! empty($locked->paystack_email_token);

                    if ($hasRemote && ! $this->paystack->disableRemoteSubscription($locked)) {
                        throw new RuntimeException('Unable to cancel existing Paystack subscription before scheduling downgrade.');
                    }

                    if ($immediate) {
                        $stateAttributes = [
                            'plan' => $targetPlan,
                            'subscription_status' => 'active',
                            'pending_downgrade_plan' => null,
                            'cancelled_at' => null,
                            'grace_ends_at' => null,
                            'paystack_subscription_code' => null,
                            'paystack_email_token' => null,
                        ];
                    } else {
                        $stateAttributes = [
                            'pending_downgrade_plan' => $targetPlan,
                            'plan_renews_at' => $locked->owner?->plan_renews_at ?? $locked->plan_renews_at ?? now()->addMonth(),
                            'paystack_subscription_code' => null,
                            'paystack_email_token' => null,
                        ];
                    }

                    if ($locked->owner) {
                        $this->entitlements->applyOwnerSubscriptionState($locked->owner, $stateAttributes, $locked);
                    } else {
                        $locked->update($stateAttributes);
                    }

                    return $locked->fresh();
                });
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }
        }

        $this->audit->log($updatedBusiness, $actor, 'subscription.downgraded', $updatedBusiness, [
            'from' => $currentPlan,
            'to' => $targetPlan,
            'immediate' => $immediate,
            'reason' => $validated['reason'] ?? null,
        ], $ipAddress);

        return response()->json([
            'status' => $immediate ? 'downgraded' : 'downgrade_scheduled',
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
        ]);
    }
}
