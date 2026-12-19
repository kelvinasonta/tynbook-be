<?php

namespace Modules\Subscription\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Data\DowngradeSubscriptionData;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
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
        private readonly PaymentGatewayManager $gateways,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, DowngradeSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        $currentPlan = $this->entitlements->resolveEffectivePlanId($business);
        $targetPlan = $this->entitlements->normalizePlanId($data->plan);

        if ((self::PLAN_RANKS[$targetPlan] ?? 0) >= (self::PLAN_RANKS[$currentPlan] ?? 0)) {
            return response()->json([
                'message' => 'Target plan must be lower than your current plan.',
            ], 422);
        }

        $immediate = $data->immediate ?? ! $this->paystack->isConfigured();

        if ($targetPlan === 'starter') {
            try {
                $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $this->gateways->redactError($e->getMessage())], 502);
            }
        } else {
            try {
                $updatedBusiness = DB::transaction(function () use ($business, $targetPlan, $immediate): Business {
                    /** @var Business $locked */
                    $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                    $subCode = $locked->paystack_subscription_code ?: $locked->owner?->paystack_subscription_code;
                    $emailToken = $locked->paystack_email_token ?: $locked->owner?->paystack_email_token;
                    $hasRemote = $this->paystack->isConfigured()
                        && ! empty($subCode)
                        && ! empty($emailToken);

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
                return response()->json(['message' => $this->gateways->redactError($e->getMessage())], 502);
            }
        }

        $this->audit->log($updatedBusiness, $actor, 'subscription.downgraded', $updatedBusiness, [
            'from' => $currentPlan,
            'to' => $targetPlan,
            'immediate' => $immediate,
            'reason' => $data->reason,
        ], $ipAddress);

        \Modules\Subscription\Events\SubscriptionDowngradedEvent::dispatch($updatedBusiness, $currentPlan, $targetPlan);

        return response()->json([
            'status' => $immediate ? 'downgraded' : 'downgrade_scheduled',
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
        ]);
    }
}
