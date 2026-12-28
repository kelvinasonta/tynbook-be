<?php

namespace Modules\Subscription\Actions;

use Modules\Subscription\Data\CheckoutSubscriptionData;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use RuntimeException;

class CheckoutSubscriptionAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, CheckoutSubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        $planId = $this->entitlements->normalizePlanId($data->plan);
        $billingCycle = $data->billing_cycle;
        $planConfig = $this->entitlements->getPlan($planId);
        if (! $planConfig) {
            return response()->json(['message' => 'Unknown subscription plan.'], 422);
        }

        if ($planId === 'starter') {
            $previous = $this->entitlements->resolveEffectivePlanId($business);
            if ($previous === 'starter') {
                return response()->json(['message' => 'Workspace is already on the Starter plan.'], 422);
            }

            $immediate = ! $this->paystack->isConfigured();
            try {
                $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);
            } catch (\RuntimeException $e) {
                abort(502, $e->getMessage());
            }

            $this->audit->log($updatedBusiness, $actor, 'subscription.downgraded', $updatedBusiness, [
                'from' => $previous,
                'to' => 'starter',
                'immediate' => $immediate,
                'via' => 'checkout',
            ], $ipAddress);

            return response()->json([
                'mode' => $immediate ? 'immediate' : 'scheduled',
                'business' => new BusinessResource($updatedBusiness),
                'usage' => $this->entitlements->usageSummary($updatedBusiness),
            ]);
        }

        $currentPlan = $this->entitlements->resolveEffectivePlanId($business);
        $currentStatus = (string) ($business->owner?->subscription_status ?? $business->subscription_status ?? 'active');
        $renewsAt = $business->owner?->plan_renews_at ?? $business->plan_renews_at;
        $notYetExpired = $renewsAt !== null && $renewsAt->gt(now());

        if ($currentPlan === $planId && $notYetExpired) {
            if ($currentStatus === 'cancelled') {
                $stateAttributes = [
                    'subscription_status' => 'active',
                    'cancelled_at' => null,
                    'pending_downgrade_plan' => null,
                    'grace_ends_at' => null,
                ];

                if ($business->owner) {
                    $this->entitlements->applyOwnerSubscriptionState($business->owner, $stateAttributes, $business);
                    $updatedBusiness = $business->fresh() ?? $business;
                } else {
                    $business->update($stateAttributes);
                    $updatedBusiness = $business->fresh() ?? $business;
                }

                $this->audit->log($updatedBusiness, $actor, 'subscription.reactivated', $updatedBusiness, [
                    'plan' => $planId,
                    'plan_renews_at' => $renewsAt->toIso8601String(),
                ], $ipAddress);

                return response()->json([
                    'mode' => 'reactivated',
                    'business' => new BusinessResource($updatedBusiness),
                    'usage' => $this->entitlements->usageSummary($updatedBusiness),
                ]);
            }

            if ($currentStatus === 'active') {
                $latestConfirmed = SubscriptionPayment::where('business_id', $business->id)
                    ->where('status', SubscriptionPayment::STATUS_CONFIRMED)
                    ->latest('id')
                    ->first();
                $isMonthlyToAnnualSwitch = $billingCycle === 'annual'
                    && ($latestConfirmed === null || $latestConfirmed->billing_period !== 'annual');

                if (! $isMonthlyToAnnualSwitch) {
                    return response()->json([
                        'message' => "Your {$planConfig['name']} plan is already active until {$renewsAt->format('d M Y')}.",
                    ], 422);
                }
            }
        }

        $amountKobo = $billingCycle === 'annual'
            ? (int) ($planConfig['annual_price_kobo'] ?? ($planConfig['price_kobo'] * 10))
            : (int) $planConfig['price_kobo'];

        $reference = 'CNG-SUB-'.$business->id.'-'.strtoupper(Str::random(10));
        $gateway = $this->gateways->resolve($data->provider);

        if (! $gateway->isConfigured()) {
            return response()->json([
                'message' => "{$gateway->label()} payment credentials are not configured on the server.",
            ], 503);
        }

        $callbackBase = SecurityHelpers::resolveTrustedFrontendUrl($data->callback_url);
        $rawCallbackPath = $data->callback_url !== null ? (string) (parse_url($data->callback_url, PHP_URL_PATH) ?: '') : '';
        $callbackPath = str_starts_with($rawCallbackPath, '/') && str_contains($rawCallbackPath, 'billing')
            ? $rawCallbackPath
            : '/billing';
        $callbackUrl = rtrim($callbackBase, '/').$callbackPath;

        $subPayment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $actor->id,
            'plan' => $planId,
            'billing_period' => $billingCycle,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
            'provider' => $gateway->key(),
            'status' => SubscriptionPayment::STATUS_PENDING,
            'metadata' => ['billing_cycle' => $billingCycle, 'provider' => $gateway->key()],
        ]);

        try {
            $init = $gateway->initializeCheckout([
                'reference' => $reference,
                'email' => $actor->email,
                'customer_name' => $actor->name ?: $business->name,
                'amount_kobo' => $amountKobo,
                'currency' => 'NGN',
                'callback_url' => $callbackUrl,
                'cancel_url' => $callbackUrl,
                'plan' => $planId,
                'billing_cycle' => $billingCycle,
                'metadata' => [
                    'purpose' => 'saas_subscription',
                    'business_id' => $business->id,
                    'user_id' => $actor->id,
                    'plan' => $planId,
                    'billing_cycle' => $billingCycle,
                ],
            ]);
        } catch (RuntimeException $e) {
            $safeMsg = $this->gateways->redactError($e->getMessage());
            $subPayment->update([
                'status' => SubscriptionPayment::STATUS_FAILED,
                'failure_reason' => Str::limit($safeMsg, 250, ''),
                'metadata' => array_merge($subPayment->metadata ?? [], ['error' => $safeMsg]),
            ]);

            return response()->json(['message' => $safeMsg], 502);
        }

        $authUrl = (string) ($init['authorization_url'] ?? '');
        $subPayment->update([
            'authorization_url' => $authUrl,
            'metadata' => array_merge($subPayment->metadata ?? [], [
                'provider_reference' => $init['provider_reference'] ?? $reference,
            ]),
        ]);

        $this->audit->log($business, $actor, 'subscription.checkout_initialized', $subPayment, [
            'provider' => $gateway->key(),
            'plan' => $planId,
            'billing_cycle' => $billingCycle,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ], $ipAddress);

        return response()->json([
            'mode' => $gateway->key(),
            'provider' => $gateway->key(),
            'authorization_url' => $authUrl,
            'reference' => $reference,
            'subscription_payment' => $subPayment->fresh(),
        ], 201);
    }
}
