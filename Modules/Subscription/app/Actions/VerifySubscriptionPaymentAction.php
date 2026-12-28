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

        $activation = $this->activateVerifiedPayment($subPayment, $verified, $business, $actor, $gateway, $ipAddress);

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

    /**
     * Reconcile recent pending checkout payments for a business when loading billing overview.
     */
    public function reconcileRecentPending(Business $business): Business
    {
        $pending = SubscriptionPayment::where('business_id', $business->id)
            ->where('status', SubscriptionPayment::STATUS_PENDING)
            ->whereNotNull('authorization_url')
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->take(3)
            ->get();

        $latestBusiness = $business;

        foreach ($pending as $subPayment) {
            $providerKey = in_array($subPayment->provider, PaymentGatewayManager::SUPPORTED_PROVIDERS, true)
                ? $subPayment->provider
                : PaymentGatewayManager::PROVIDER_PAYSTACK;
            $gateway = $this->gateways->resolve($providerKey);
            if (! $gateway->isConfigured()) {
                continue;
            }

            $providerRef = is_array($subPayment->metadata) && isset($subPayment->metadata['provider_reference'])
                ? (string) $subPayment->metadata['provider_reference']
                : null;

            try {
                $verified = $gateway->verifyTransaction($subPayment->reference, $providerRef);
            } catch (\Throwable) {
                continue;
            }

            if ($verified['status'] === 'success'
                && $verified['amount_kobo'] >= $subPayment->amount_kobo
                && $verified['currency'] === 'NGN') {
                $actor = $subPayment->user ?? $business->owner;
                $activation = $this->activateVerifiedPayment($subPayment, $verified, $latestBusiness, $actor, $gateway, null);
                $latestBusiness = $activation['business'];
                if (! $activation['already_processed']) {
                    \Modules\Subscription\Events\SubscriptionActivatedEvent::dispatch($activation['business'], $activation['payment']);
                }
            } elseif ($verified['status'] === 'failed') {
                $subPayment->update([
                    'status' => SubscriptionPayment::STATUS_FAILED,
                    'failure_reason' => Str::limit($verified['gateway_response'] ?: 'failed', 250, ''),
                ]);
            }
        }

        return $latestBusiness->fresh() ?? $latestBusiness;
    }

    /**
     * @param  array<string, mixed>  $verified
     * @return array{already_processed: bool, business: Business, payment: SubscriptionPayment}
     */
    private function activateVerifiedPayment(
        SubscriptionPayment $subPayment,
        array $verified,
        Business $business,
        ?User $actor,
        \Modules\Payments\Contracts\PaymentGatewayInterface $gateway,
        ?string $ipAddress,
    ): array {
        return DB::transaction(function () use ($subPayment, $verified, $business, $actor, $gateway, $ipAddress): array {
            /** @var SubscriptionPayment $locked */
            $locked = SubscriptionPayment::whereKey($subPayment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return ['already_processed' => true, 'business' => $business->fresh(), 'payment' => $locked];
            }

            $updatedBusiness = $this->paystack->activateSubscriptionPayment($locked, $verified['raw']);
            if ($updatedBusiness->owner) {
                $this->entitlements->syncOwnerWorkspaces($updatedBusiness->owner, $locked->plan);
            }

            if ($actor) {
                $this->audit->log($updatedBusiness, $actor, 'subscription.activated', $locked, [
                    'provider' => $gateway->key(),
                    'plan' => $locked->plan,
                    'amount_kobo' => $locked->amount_kobo,
                    'reference' => $locked->reference,
                ], $ipAddress);
            }

            return ['already_processed' => false, 'business' => $updatedBusiness, 'payment' => $locked->fresh()];
        });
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
