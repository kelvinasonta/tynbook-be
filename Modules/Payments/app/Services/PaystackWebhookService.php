<?php

namespace Modules\Payments\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Services\PaystackService;
use Modules\Payments\Services\ReceiptService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class PaystackWebhookService
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly PaystackService $paystack,
        private readonly EntitlementService $entitlements,
        private readonly ReceiptService $receipts,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $signature = trim((string) $request->header('X-Paystack-Signature', ''));
        if ($signature === '') {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $hasValidPlatformSig = $this->hasValidPlatformSignature($request);

        $payload = $request->json()->all();
        $event = (string) ($payload['event'] ?? '');
        $data = (array) ($payload['data'] ?? []);
        $metadata = (array) ($data['metadata'] ?? []);

        if (in_array($event, ['subscription.create', 'subscription.disable', 'subscription.not_renew', 'invoice.payment_failed'], true)) {
            if (! $hasValidPlatformSig) {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }

            return match ($event) {
                'subscription.create' => $this->handleSubscriptionCreate($request, $data, $metadata),
                'subscription.disable', 'subscription.not_renew' => $this->handleSubscriptionCancelled($request, $event, $data, $metadata),
                'invoice.payment_failed' => $this->handleInvoicePaymentFailed($request, $data, $metadata),
            };
        }

        if ($event !== 'charge.success') {
            if (! $hasValidPlatformSig) {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }

            return response()->json(['status' => 'ignored']);
        }

        if ($this->isSaasSubscriptionCharge($data, $metadata)) {
            if (! $hasValidPlatformSig) {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }

            return $this->handleSaasSubscriptionCharge($request, $data, $metadata);
        }

        return $this->handleClientInvoiceCharge($request, $data, $metadata, $hasValidPlatformSig, $signature);
    }

    private function hasValidPlatformSignature(Request $request): bool
    {
        $platformSecret = trim((string) config('services.paystack.secret_key'));
        $signature = trim((string) $request->header('X-Paystack-Signature', ''));

        if ($platformSecret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $request->getContent(), $platformSecret), $signature);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function isSaasSubscriptionCharge(array $data, array $metadata): bool
    {
        if (($metadata['purpose'] ?? null) === 'saas_subscription') {
            return true;
        }

        if (! empty($metadata['invoice_token'])) {
            return false;
        }

        $planCode = $this->extractPlanCode($data);
        if ($planCode !== null && $this->paystack->planIdForCode($planCode) !== null) {
            return true;
        }

        $customerCode = trim((string) ($data['customer']['customer_code'] ?? ''));
        if ($customerCode !== '' && Business::where('paystack_customer_code', $customerCode)->exists()) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function handleSaasSubscriptionCharge(Request $request, array $data, array $metadata): JsonResponse
    {
        if (! $this->hasValidPlatformSignature($request)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $reference = (string) ($data['reference'] ?? '');
        $amountKobo = (int) ($data['amount'] ?? 0);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($reference === '' || $amountKobo <= 0) {
            return response()->json(['message' => 'Missing subscription webhook metadata.'], 422);
        }
        if ($currency !== 'NGN') {
            return response()->json(['message' => 'Unsupported subscription currency.'], 422);
        }

        $plans = $this->entitlements->plans();

        $resolution = DB::transaction(function () use ($data, $metadata, $plans, $reference, $amountKobo): array {
            $subPayment = SubscriptionPayment::where('reference', $reference)->lockForUpdate()->first();

            if ($subPayment && $subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return ['status' => 'already_processed'];
            }

            if (! $subPayment) {
                $businessId = (int) ($metadata['business_id'] ?? 0);
                $customerCode = trim((string) ($data['customer']['customer_code'] ?? ''));

                $business = $businessId > 0
                    ? Business::whereKey($businessId)->lockForUpdate()->first()
                    : null;

                if (! $business && $customerCode !== '') {
                    $business = Business::where('paystack_customer_code', $customerCode)->lockForUpdate()->first();
                }

                $planId = $this->entitlements->normalizePlanId((string) ($metadata['plan'] ?? ''));
                if (! isset($plans[$planId])) {
                    $planId = $this->paystack->planIdForCode($this->extractPlanCode($data)) ?? '';
                }
                if (! isset($plans[$planId]) && $business) {
                    $candidate = $this->entitlements->normalizePlanId((string) ($business->pending_downgrade_plan ?: $business->plan));
                    if ($candidate !== 'starter' && isset($plans[$candidate])) {
                        $planId = $candidate;
                    }
                }

                if (! $business || ! isset($plans[$planId]) || $planId === 'starter') {
                    return ['status' => 'not_found'];
                }

                $planConfig = $plans[$planId];
                $rawCycle = strtolower(trim((string) ($metadata['billing_cycle'] ?? '')));
                $billingPeriod = $rawCycle === 'annual' ? 'annual' : 'monthly';
                $requiredKobo = $billingPeriod === 'annual'
                    ? (int) ($planConfig['annual_price_kobo'] ?? ($planConfig['price_kobo'] * 10))
                    : (int) $planConfig['price_kobo'];

                if ($requiredKobo <= 0) {
                    return ['status' => 'not_found'];
                }

                $subPayment = SubscriptionPayment::create([
                    'business_id' => $business->id,
                    'user_id' => isset($metadata['user_id']) ? (int) $metadata['user_id'] : $business->owner_id,
                    'plan' => $planId,
                    'billing_period' => $billingPeriod,
                    'amount_kobo' => $requiredKobo,
                    'reference' => $reference,
                    'invoice_code' => $data['invoice_code'] ?? $data['invoice']['invoice_code'] ?? null,
                    'provider' => 'paystack',
                    'status' => SubscriptionPayment::STATUS_PENDING,
                ]);
            }

            if ($amountKobo < $subPayment->amount_kobo) {
                return ['status' => 'insufficient_amount'];
            }

            return [
                'status' => 'ready',
                'payment' => $subPayment,
            ];
        });

        if ($resolution['status'] === 'already_processed') {
            return response()->json(['status' => 'already_processed']);
        }

        if ($resolution['status'] === 'not_found') {
            return response()->json(['message' => 'Subscription target not found.'], 404);
        }

        if ($resolution['status'] === 'insufficient_amount') {
            return response()->json(['message' => 'Insufficient subscription payment amount.'], 422);
        }

        /** @var SubscriptionPayment $subPayment */
        $subPayment = $resolution['payment'];
        $updatedBusiness = $this->paystack->activateSubscriptionPayment($subPayment, $data);

        $this->audit->log($updatedBusiness, null, 'subscription.paystack_webhook', $subPayment, [
            'plan' => $subPayment->plan,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ], $request->ip());

        \Modules\Subscription\Events\SubscriptionActivatedEvent::dispatch($updatedBusiness, $subPayment);

        return response()->json([
            'status' => 'processed',
            'subscription_payment_id' => $subPayment->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function handleSubscriptionCreate(Request $request, array $data, array $metadata): JsonResponse
    {
        $business = $this->resolveBusinessFromWebhook($data, $metadata);
        if (! $business) {
            return response()->json(['message' => 'Business not found.'], 404);
        }

        $subscriptionCode = $data['subscription_code'] ?? null;
        $emailToken = $data['email_token'] ?? null;
        $customerCode = $data['customer']['customer_code'] ?? null;
        $nextPaymentDate = $this->parseDate($data['next_payment_date'] ?? null);

        $updated = DB::transaction(function () use ($business, $subscriptionCode, $emailToken, $customerCode, $nextPaymentDate): Business {
            /** @var Business $locked */
            $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            $stateAttributes = [
                'paystack_subscription_code' => $subscriptionCode ?: ($locked->owner?->paystack_subscription_code ?? $locked->paystack_subscription_code),
                'paystack_email_token' => $emailToken ?: ($locked->owner?->paystack_email_token ?? $locked->paystack_email_token),
                'paystack_customer_code' => $customerCode ?: ($locked->owner?->paystack_customer_code ?? $locked->paystack_customer_code),
                'plan_renews_at' => $nextPaymentDate ?: ($locked->owner?->plan_renews_at ?? $locked->plan_renews_at ?? now()->addMonth()),
            ];

            if ($locked->owner) {
                $this->entitlements->applyOwnerSubscriptionState($locked->owner, $stateAttributes, $locked);
            } else {
                $locked->update($stateAttributes);
            }

            return $locked->fresh();
        });

        $this->audit->log($updated, null, 'subscription.created', $updated, [
            'subscription_code' => $updated->paystack_subscription_code,
            'customer_code' => $updated->paystack_customer_code,
            'plan_renews_at' => $updated->plan_renews_at?->toIso8601String(),
        ], $request->ip());

        return response()->json(['status' => 'processed']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function handleSubscriptionCancelled(Request $request, string $event, array $data, array $metadata): JsonResponse
    {
        $business = $this->resolveBusinessFromWebhook($data, $metadata);
        if (! $business) {
            return response()->json(['message' => 'Business not found.'], 404);
        }

        $updated = DB::transaction(function () use ($business): Business {
            /** @var Business $locked */
            $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            $stateAttributes = [
                'cancelled_at' => $locked->owner?->cancelled_at ?? $locked->cancelled_at ?? now(),
                'subscription_status' => 'cancelled',
                'pending_downgrade_plan' => $locked->owner?->pending_downgrade_plan ?? $locked->pending_downgrade_plan ?? 'starter',
            ];

            if ($locked->owner) {
                $this->entitlements->applyOwnerSubscriptionState($locked->owner, $stateAttributes, $locked);
            } else {
                $locked->update($stateAttributes);
            }

            return $locked->fresh();
        });

        $this->audit->log($updated, null, 'subscription.cancelled', $updated, [
            'event' => $event,
            'subscription_code' => $data['subscription_code'] ?? $updated->paystack_subscription_code,
            'plan_renews_at' => $updated->plan_renews_at?->toIso8601String(),
        ], $request->ip());

        \Modules\Subscription\Events\SubscriptionCancelledEvent::dispatch($updated, (string) ($updated->plan ?? 'growth'));

        return response()->json(['status' => 'processed']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function handleInvoicePaymentFailed(Request $request, array $data, array $metadata): JsonResponse
    {
        $business = $this->resolveBusinessFromWebhook($data, $metadata);
        if (! $business) {
            return response()->json(['message' => 'Business not found.'], 404);
        }

        $reason = (string) (
            $data['transaction']['gateway_response']
            ?? $data['gateway_response']
            ?? $data['description']
            ?? 'Subscription renewal payment failed.'
        );
        $reference = isset($data['transaction']['reference'])
            ? (string) $data['transaction']['reference']
            : (isset($data['reference']) ? (string) $data['reference'] : null);
        $invoiceCode = isset($data['invoice_code']) ? (string) $data['invoice_code'] : null;

        $updated = $this->paystack->recordFailedRenewal($business, $reason, $reference, $invoiceCode);

        $this->audit->log($updated, null, 'subscription.payment_failed', $updated, [
            'reason' => $reason,
            'reference' => $reference,
            'invoice_code' => $invoiceCode,
            'failed_payment_attempts' => $updated->failed_payment_attempts,
            'subscription_status' => $updated->subscription_status,
            'grace_ends_at' => $updated->grace_ends_at?->toIso8601String(),
        ], $request->ip());

        \Modules\Subscription\Events\SubscriptionPaymentFailedEvent::dispatch(
            $updated,
            isset($data['amount']) ? (int) $data['amount'] : null,
        );

        return response()->json([
            'status' => 'processed',
            'subscription_status' => $updated->subscription_status,
            'grace_ends_at' => $updated->grace_ends_at?->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function resolveBusinessFromWebhook(array $data, array $metadata): ?Business
    {
        $subscriptionCode = trim((string) (
            $data['subscription_code']
            ?? $data['subscription']['subscription_code']
            ?? ''
        ));
        if ($subscriptionCode !== '') {
            $match = Business::where('paystack_subscription_code', $subscriptionCode)->first();
            if ($match) {
                return $match;
            }
        }

        $customerCode = trim((string) ($data['customer']['customer_code'] ?? ''));
        if ($customerCode !== '') {
            $match = Business::where('paystack_customer_code', $customerCode)->first();
            if ($match) {
                return $match;
            }
        }

        $businessId = (int) ($metadata['business_id'] ?? 0);
        if ($businessId > 0) {
            $match = Business::find($businessId);
            if ($match) {
                return $match;
            }
        }

        $email = trim((string) ($data['customer']['email'] ?? ''));
        if ($email !== '') {
            $matches = Business::where('email', $email)->limit(2)->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractPlanCode(array $data): ?string
    {
        $rawPlan = $data['plan'] ?? $data['plan_object']['plan_code'] ?? null;
        if (is_array($rawPlan)) {
            $code = trim((string) ($rawPlan['plan_code'] ?? ''));

            return $code !== '' ? $code : null;
        }

        if (is_string($rawPlan)) {
            $code = trim($rawPlan);

            return $code !== '' ? $code : null;
        }

        return null;
    }

    private function parseDate(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function handleClientInvoiceCharge(
        Request $request,
        array $data,
        array $metadata,
        bool $hasValidPlatformSig,
        string $signature
    ): JsonResponse {
        $invoiceToken = trim((string) ($metadata['invoice_token'] ?? ''));
        $invoice = $invoiceToken !== ''
            ? Invoice::where('public_token', $invoiceToken)->with('business')->first()
            : null;

        if (! $hasValidPlatformSig) {
            if ($invoiceToken === '') {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }

            $secret = trim((string) ($invoice?->business?->paystack_secret_key ?? ''));

            if ($secret === '' || ! hash_equals(hash_hmac('sha512', $request->getContent(), $secret), $signature)) {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }
        }

        $reference = trim((string) ($data['reference'] ?? ''));
        $amountKobo = (int) ($data['amount'] ?? 0);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));

        if ($reference === '' || $invoiceToken === '' || $amountKobo <= 0) {
            return response()->json(['message' => 'Invalid webhook payload.'], 422);
        }

        if (! $invoice || ! $invoice->business) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        $expectedCurrency = strtoupper((string) ($invoice->business->currency ?: 'NGN'));
        if ($currency !== $expectedCurrency) {
            return response()->json(['message' => 'Unsupported currency for invoice workspace.'], 422);
        }

        if (! ($this->entitlements->planFor($invoice->business)['paystack_webhook'] ?? false) && empty($invoice->business->paystack_secret_key)) {
            return response()->json([
                'message' => 'Paystack webhook auto-reconciliation requires a Growth or Business plan.',
            ], 402);
        }

        $outcome = DB::transaction(function () use ($invoice, $reference, $amountKobo, $data): array {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (Payment::where('business_id', $lockedInvoice->business_id)
                ->where('reference', $reference)
                ->where('status', Payment::STATUS_CONFIRMED)
                ->exists()) {
                return ['status' => 'already_processed'];
            }

            try {
                $payment = $this->invoiceService->recordPayment($lockedInvoice, [
                    'amount_kobo' => $amountKobo,
                    'method' => 'paystack',
                    'reference' => $reference,
                    'payer_name' => $data['customer']['email'] ?? 'Paystack Checkout',
                    'notes' => 'Auto-reconciled via Paystack webhook',
                ], Payment::STATUS_CONFIRMED);
            } catch (InvalidArgumentException $e) {
                return ['status' => 'rejected', 'message' => $e->getMessage()];
            }

            return ['status' => 'processed', 'payment' => $payment];
        });

        if ($outcome['status'] === 'already_processed') {
            return response()->json(['status' => 'already_processed']);
        }
        if ($outcome['status'] === 'rejected') {
            return response()->json(['status' => 'ignored', 'message' => $outcome['message']], 422);
        }

        /** @var Payment $payment */
        $payment = $outcome['payment'];

        if ($payment->receipt) {
            $this->receipts->dispatchConfirmations(
                $payment->receipt,
                null,
                null,
                null,
                null,
                null,
                $request->ip()
            );
        }

        $this->audit->log($invoice->business, null, 'payment.paystack_webhook', $payment, [
            'invoice_number' => $invoice->invoice_number,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
            'receipt_number' => $payment->receipt?->receipt_number,
        ], $request->ip());

        return response()->json([
            'status' => 'processed',
            'payment_id' => $payment->id,
            'receipt_id' => $payment->receipt?->id,
            'receipt_number' => $payment->receipt?->receipt_number,
        ]);
    }
}
