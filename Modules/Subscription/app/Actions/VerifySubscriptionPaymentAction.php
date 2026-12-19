<?php

namespace Modules\Subscription\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Data\VerifySubscriptionData;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use RuntimeException;

class VerifySubscriptionPaymentAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly PaymentGatewayManager $gateways,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, VerifySubscriptionData $data, ?string $ipAddress = null): JsonResponse
    {
        $subPayment = SubscriptionPayment::where('business_id', $business->id)
            ->where('reference', $data->reference)
            ->firstOrFail();

        if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
            return $this->alreadyProcessedResponse($business, $subPayment);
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
            return response()->json(['message' => $this->gateways->redactError($e->getMessage())], 502);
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

        $activation = DB::transaction(function () use ($subPayment, $verified, $business, $actor, $gateway, $ipAddress): array {
            /** @var SubscriptionPayment $locked */
            $locked = SubscriptionPayment::whereKey($subPayment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return ['already_processed' => true, 'business' => $business->fresh(), 'payment' => $locked];
            }

            $updatedBusiness = $this->paystack->activateSubscriptionPayment($locked, $verified['raw']);

            $this->audit->log($updatedBusiness, $actor, 'subscription.activated', $locked, [
                'provider' => $gateway->key(),
                'plan' => $locked->plan,
                'amount_kobo' => $locked->amount_kobo,
                'reference' => $locked->reference,
            ], $ipAddress);

            return ['already_processed' => false, 'business' => $updatedBusiness, 'payment' => $locked->fresh()];
        });

        if ($activation['already_processed']) {
            return $this->alreadyProcessedResponse($activation['business'], $activation['payment']);
        }

        \Modules\Subscription\Events\SubscriptionActivatedEvent::dispatch($activation['business'], $activation['payment']);

        return response()->json([
            'status' => 'confirmed',
            'provider' => $gateway->key(),
            'business' => new BusinessResource($activation['business']),
            'usage' => $this->entitlements->usageSummary($activation['business']),
            'subscription_payment' => $activation['payment'],
        ]);
    }

    private function alreadyProcessedResponse(Business $business, SubscriptionPayment $subPayment): JsonResponse
    {
        $fresh = $business->fresh() ?? $business;

        return response()->json([
            'status' => 'already_processed',
            'business' => new BusinessResource($fresh),
            'usage' => $this->entitlements->usageSummary($fresh),
            'subscription_payment' => $subPayment,
        ]);
    }
}
