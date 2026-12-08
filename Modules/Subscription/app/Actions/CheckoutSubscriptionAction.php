<?php

namespace Modules\Subscription\Actions;

use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Auth\Models\User;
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
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): JsonResponse
    {
        $planId = $this->entitlements->normalizePlanId((string) $validated['plan']);
        $billingCycle = ($validated['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';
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
            $updatedBusiness = $this->paystack->cancelSubscription($business, 'starter', $immediate);

            $this->audit->log($updatedBusiness, $actor, 'subscription.downgraded', $updatedBusiness, [
                'from' => $previous,
                'to' => 'starter',
                'immediate' => $immediate,
                'via' => 'checkout',
            ], $ipAddress);

            return response()->json([
                'mode' => $immediate ? 'immediate' : 'scheduled',
                'business' => $updatedBusiness,
                'usage' => $this->entitlements->usageSummary($updatedBusiness),
            ]);
        }

        $amountKobo = $billingCycle === 'annual'
            ? (int) ($planConfig['annual_price_kobo'] ?? ($planConfig['price_kobo'] * 10))
            : (int) $planConfig['price_kobo'];

        $reference = 'CNG-SUB-'.$business->id.'-'.strtoupper(Str::random(10));

        if (! $this->paystack->isConfigured()) {
            if (! app()->environment(['local', 'testing']) && ! config('billing.allow_sandbox', false)) {
                return response()->json([
                    'message' => 'Paystack payment credentials are not configured on the server.',
                ], 503);
            }

            $subPayment = SubscriptionPayment::create([
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'plan' => $planId,
                'billing_period' => $billingCycle,
                'amount_kobo' => $amountKobo,
                'reference' => $reference,
                'provider' => 'sandbox',
                'status' => SubscriptionPayment::STATUS_PENDING,
                'metadata' => ['mode' => 'sandbox', 'billing_cycle' => $billingCycle],
            ]);

            $updatedBusiness = $this->paystack->activateSubscriptionPayment($subPayment);

            $this->audit->log($updatedBusiness, $actor, 'subscription.changed', $subPayment, [
                'to' => $planId,
                'billing_cycle' => $billingCycle,
                'mode' => 'sandbox',
                'reference' => $reference,
            ], $ipAddress);

            return response()->json([
                'mode' => 'sandbox',
                'business' => $updatedBusiness,
                'usage' => $this->entitlements->usageSummary($updatedBusiness),
                'subscription_payment' => $subPayment->fresh(),
            ]);
        }

        $callbackBase = SecurityHelpers::resolveTrustedFrontendUrl($validated['callback_url'] ?? null);
        $rawCallbackPath = isset($validated['callback_url']) ? (string) (parse_url((string) $validated['callback_url'], PHP_URL_PATH) ?: '') : '';
        $callbackPath = str_starts_with($rawCallbackPath, '/') && str_contains($rawCallbackPath, 'billing')
            ? $rawCallbackPath
            : '/billing';
        $callbackUrl = rtrim($callbackBase, '/').$callbackPath;

        $payload = [
            'email' => $actor->email,
            'amount' => $amountKobo,
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => [
                'purpose' => 'saas_subscription',
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'plan' => $planId,
                'billing_cycle' => $billingCycle,
            ],
        ];

        $planCode = $billingCycle === 'monthly' ? $this->paystack->planCodeFor($planId) : null;
        if ($planCode !== null) {
            $payload['plan'] = $planCode;
        }

        $subPayment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $actor->id,
            'plan' => $planId,
            'billing_period' => $billingCycle,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
            'provider' => 'paystack',
            'status' => SubscriptionPayment::STATUS_PENDING,
            'metadata' => ['plan_code' => $planCode, 'billing_cycle' => $billingCycle],
        ]);

        try {
            $data = $this->paystack->initializeTransaction($payload);
        } catch (RuntimeException $e) {
            $safeMsg = SecurityHelpers::redactSecrets($e->getMessage(), [(string) config('services.paystack.secret_key')]);
            $subPayment->update([
                'status' => SubscriptionPayment::STATUS_FAILED,
                'failure_reason' => Str::limit($safeMsg, 250, ''),
                'metadata' => array_merge($subPayment->metadata ?? [], ['error' => $safeMsg]),
            ]);

            return response()->json(['message' => $safeMsg], 502);
        }

        $authUrl = (string) ($data['authorization_url'] ?? '');
        $subPayment->update(['authorization_url' => $authUrl]);

        $this->audit->log($business, $actor, 'subscription.checkout_initialized', $subPayment, [
            'plan' => $planId,
            'billing_cycle' => $billingCycle,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ], $ipAddress);

        return response()->json([
            'mode' => 'paystack',
            'authorization_url' => $authUrl,
            'reference' => $reference,
            'subscription_payment' => $subPayment->fresh(),
        ], 201);
    }
}
