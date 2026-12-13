<?php

namespace Modules\Subscription\Actions;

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
                'business' => new BusinessResource($updatedBusiness),
                'usage' => $this->entitlements->usageSummary($updatedBusiness),
            ]);
        }

        $amountKobo = $billingCycle === 'annual'
            ? (int) ($planConfig['annual_price_kobo'] ?? ($planConfig['price_kobo'] * 10))
            : (int) $planConfig['price_kobo'];

        $reference = 'CNG-SUB-'.$business->id.'-'.strtoupper(Str::random(10));
        $gateway = $this->gateways->resolve(isset($validated['provider']) ? (string) $validated['provider'] : null);

        if (! $gateway->isConfigured()) {
            if (! app()->environment(['local', 'testing']) && ! config('billing.allow_sandbox', false)) {
                return response()->json([
                    'message' => "{$gateway->label()} payment credentials are not configured on the server.",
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
                'metadata' => ['mode' => 'sandbox', 'billing_cycle' => $billingCycle, 'requested_provider' => $gateway->key()],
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
                'provider' => 'sandbox',
                'business' => new BusinessResource($updatedBusiness),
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
            $safeMsg = SecurityHelpers::redactSecrets($e->getMessage(), [
                (string) config('services.paystack.secret_key'),
                (string) config('services.bachs.secret_key'),
                (string) config('services.flutterwave.secret_key'),
            ]);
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
