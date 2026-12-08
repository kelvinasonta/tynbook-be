<?php

namespace Modules\Subscription\Actions;

use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Auth\Models\User;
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
                'business' => $business->fresh(),
                'usage' => $this->entitlements->usageSummary($business->fresh()),
                'subscription_payment' => $subPayment,
            ]);
        }

        try {
            $data = $this->paystack->verifyTransaction($subPayment->reference);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $txStatus = (string) ($data['status'] ?? '');
        $txAmount = (int) ($data['amount'] ?? 0);
        $txCurrency = strtoupper((string) ($data['currency'] ?? 'NGN'));

        if ($txStatus !== 'success' || $txAmount < $subPayment->amount_kobo || $txCurrency !== 'NGN') {
            if (in_array($txStatus, ['failed', 'abandoned', 'reversed'], true)) {
                $subPayment->update([
                    'status' => SubscriptionPayment::STATUS_FAILED,
                    'failure_reason' => Str::limit((string) ($data['gateway_response'] ?? $txStatus), 250, ''),
                ]);
            }

            return response()->json([
                'message' => 'Paystack transaction has not been confirmed for the full plan amount.',
            ], 422);
        }

        $updatedBusiness = $this->paystack->activateSubscriptionPayment($subPayment, $data);

        $this->audit->log($updatedBusiness, $actor, 'subscription.activated', $subPayment, [
            'plan' => $subPayment->plan,
            'amount_kobo' => $subPayment->amount_kobo,
            'reference' => $subPayment->reference,
        ], $ipAddress);

        return response()->json([
            'status' => 'confirmed',
            'business' => $updatedBusiness,
            'usage' => $this->entitlements->usageSummary($updatedBusiness),
            'subscription_payment' => $subPayment->fresh(),
        ]);
    }
}
