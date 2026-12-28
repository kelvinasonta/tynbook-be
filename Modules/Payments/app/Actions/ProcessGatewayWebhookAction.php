<?php

namespace Modules\Payments\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Models\SubscriptionPayment;

class ProcessGatewayWebhookAction
{
    public function __construct(
        private readonly PaystackService $subscriptionActivator,
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    public function execute(
        string $provider,
        string $event,
        string $reference,
        int $amountKobo,
        array $data,
        array $metadata,
        string $payerName,
        ?Invoice $matchedInvoice = null,
        bool $allowSubscription = true,
        string $currency = 'NGN',
    ): JsonResponse {
        $currency = strtoupper(trim($currency ?: 'NGN'));
        if ($amountKobo <= 0) {
            return response()->json(['message' => 'Invalid payment amount.'], 422);
        }

        if ($allowSubscription) {
            $subResolution = DB::transaction(function () use ($reference, $amountKobo, $currency): array {
                $subPayment = SubscriptionPayment::where('reference', $reference)->lockForUpdate()->first();
                if (! $subPayment) {
                    return ['status' => 'not_found'];
                }
                if ($currency !== 'NGN') {
                    return ['status' => 'currency_mismatch'];
                }
                if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
                    return ['status' => 'already_processed'];
                }
                if ($amountKobo < $subPayment->amount_kobo) {
                    return ['status' => 'amount_mismatch'];
                }

                return ['status' => 'ready', 'payment' => $subPayment];
            });

            if ($subResolution['status'] === 'currency_mismatch') {
                return response()->json(['message' => 'Unsupported currency.'], 422);
            }
            if ($subResolution['status'] === 'already_processed') {
                return response()->json(['status' => 'already_processed']);
            }
            if ($subResolution['status'] === 'amount_mismatch') {
                return response()->json(['message' => 'Amount mismatch.'], 422);
            }
            if ($subResolution['status'] === 'ready') {
                /** @var SubscriptionPayment $subPayment */
                $subPayment = $subResolution['payment'];
                $updatedBusiness = $this->subscriptionActivator->activateSubscriptionPayment($subPayment, $data);
                $this->audit->log($updatedBusiness, null, "subscription.{$provider}_webhook", $subPayment, [
                    'reference' => $reference,
                    'event' => $event,
                ]);

                \Modules\Subscription\Events\SubscriptionActivatedEvent::dispatch($updatedBusiness, $subPayment);

                return response()->json(['status' => 'processed', 'scope' => 'subscription']);
            }
        }

        $invoice = $matchedInvoice ?? $this->resolveInvoiceFromMetadata($metadata);
        if (! $invoice) {
            return response()->json(['status' => 'ignored', 'reason' => 'no_matching_record']);
        }

        $expectedCurrency = strtoupper((string) ($invoice->business?->currency ?: 'NGN'));
        if ($currency !== $expectedCurrency) {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $outcome = DB::transaction(function () use ($invoice, $amountKobo, $provider, $reference, $payerName): array {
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
                    'method' => $provider,
                    'reference' => $reference,
                    'payer_name' => $payerName,
                    'notes' => 'Auto-reconciled via ' . ucfirst($provider) . ' webhook',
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
        $this->audit->log($invoice->business, null, "payment.{$provider}_webhook", $payment, [
            'invoice_number' => $invoice->invoice_number,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ]);

        return response()->json(['status' => 'processed', 'scope' => 'invoice']);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function resolveInvoiceFromMetadata(array $metadata): ?Invoice
    {
        $invoiceUuid = trim((string) ($metadata['invoice_uuid'] ?? ''));
        $invoiceToken = trim((string) ($metadata['invoice_token'] ?? ''));
        $invoiceNumber = trim((string) ($metadata['invoice_number'] ?? ''));
        $businessId = (int) ($metadata['business_id'] ?? 0);
        $businessUuid = trim((string) ($metadata['business_uuid'] ?? ''));

        if ($invoiceUuid !== '') {
            return Invoice::where('uuid', $invoiceUuid)->with('business')->first();
        }
        if ($invoiceToken !== '') {
            return Invoice::where('public_token', $invoiceToken)->with('business')->first();
        }
        if ($invoiceNumber !== '' && ($businessId > 0 || $businessUuid !== '')) {
            return Invoice::where('invoice_number', $invoiceNumber)
                ->when($businessId > 0, fn ($q) => $q->where('business_id', $businessId))
                ->when($businessUuid !== '', fn ($q) => $q->whereHas('business', fn ($bq) => $bq->where('uuid', $businessUuid)))
                ->with('business')
                ->first();
        }

        return null;
    }
}
