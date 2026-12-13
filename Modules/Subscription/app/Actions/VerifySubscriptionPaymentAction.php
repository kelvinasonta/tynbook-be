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
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use RuntimeException;

class VerifySubscriptionPaymentAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, string $reference, ?string $ipAddress = null): JsonResponse
    {
        $subPayment = SubscriptionPayment::where('business_id', $business->id)
            ->where('reference', $reference)
            ->firstOrFail();

        if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
            return response()->json([
                'status' => 'already_processed',
                'business' => new BusinessResource($business->fresh()),
                'usage' => $this->entitlements->usageSummary($business->fresh()),
                'subscription_payment' => $subPayment,
            ]);
        }

        $providerKey = in_array($subPayment->provider, PaymentGatewayManager::SUPPORTED_PROVIDERS, true)
            ? $subPayment->provider
            : PaymentGatewayManager::PROVIDER_PAYSTACK;
        $gateway = $this->gateways->resolve($providerKey);
        $providerRef = is_array($subPayment->metadata) && isset($subPayment->metadata['provider_reference'])
            ? (string) $subPayment->metadata['provider_reference']
            : null;

        try {
            $verified = $gateway->verifyTransaction($subPayment->reference, $providerRef);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $txStatus = $verified['status'];
        $txAmount = $verified['amount_kobo'];
        $txCurrency = $verified['currency'];

        if ($txStatus !== 'success' || $txAmount < $subPayment->amount_kobo || $txCurrency !== 'NGN') {
            if ($txStatus === 'failed') {
                $subPayment->update([
                    'status' => SubscriptionPayment::STATUS_FAILED,
                    'failure_reason' => Str::limit($verified['gateway_response'] ?: $txStatus, 250, ''),
                ]);
            }

            return response()->json([
                'message' => "{$gateway->label()} transaction has not been confirmed for the full plan amount.",
            ], 422);
        }

        $updatedBusiness = $this->paystack->activateSubscriptionPayment($subPayment, $verified['raw']);

        $this->audit->log($updatedBusiness, $actor, 'subscription.activated', $subPayment, [
            'provider' => $gateway->key(),
            'plan' => $subPayment->plan,
            'amount_kobo' => $subPayment->amount_kobo,
            'reference' => $subPayment->reference,
        ], $ipAddress);

        return response()->json([
            'status' => 'confirmed',
            'provider' => $gateway->key(),
            'business' => new BusinessResource($updatedBusiness),
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
            'subscription_payment' => $subPayment->fresh(),
        ]);
    }
}
