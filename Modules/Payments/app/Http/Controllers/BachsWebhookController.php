<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\BachsService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Models\SubscriptionPayment;

class BachsWebhookController extends Controller
{
    public function __construct(
        private readonly BachsService $bachs,
        private readonly PaystackService $subscriptionActivator,
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-Bachs-Signature', '');

        if (! $this->bachs->verifyWebhookSignature($rawBody, $signature)) {
            return response()->json(['message' => 'Invalid Bachs webhook signature.'], 401);
        }

        $payload = $request->json()->all();
        $event = strtolower((string) ($payload['event'] ?? $payload['type'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if (! in_array($event, ['collection.succeeded', 'checkout.session.completed', 'payment.succeeded'], true)) {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $reference = trim((string) ($data['reference'] ?? $metadata['reference'] ?? ''));

        if ($reference === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'missing_reference']);
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($currency !== 'NGN') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $amountKobo = (int) ($data['amount'] ?? $data['amount_total'] ?? 0);

        // 1. SaaS Subscription Payment reconciliation
        $subResolution = DB::transaction(function () use ($reference, $amountKobo): array {
            $subPayment = SubscriptionPayment::where('reference', $reference)->lockForUpdate()->first();
            if (! $subPayment) {
                return ['status' => 'not_found'];
            }
            if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return ['status' => 'already_processed'];
            }
            if ($amountKobo < $subPayment->amount_kobo) {
                return ['status' => 'amount_mismatch'];
            }

            return ['status' => 'ready', 'payment' => $subPayment];
        });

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
            $this->audit->log($updatedBusiness, null, 'subscription.bachs_webhook', $subPayment, [
                'reference' => $reference,
                'event' => $event,
            ]);

            return response()->json(['status' => 'processed', 'scope' => 'subscription']);
        }

        // 2. Invoice Payment reconciliation (scoped by UUID, public token, or business + invoice_number)
        $invoiceNumber = trim((string) ($metadata['invoice_number'] ?? ''));
        $invoiceUuid = trim((string) ($metadata['invoice_uuid'] ?? ''));
        $invoiceToken = trim((string) ($metadata['invoice_token'] ?? ''));
        $businessId = (int) ($metadata['business_id'] ?? 0);
        $businessUuid = trim((string) ($metadata['business_uuid'] ?? ''));

        $invoice = null;
        if ($invoiceUuid !== '') {
            $invoice = Invoice::where('uuid', $invoiceUuid)->with('business')->first();
        } elseif ($invoiceToken !== '') {
            $invoice = Invoice::where('public_token', $invoiceToken)->with('business')->first();
        } elseif ($invoiceNumber !== '' && ($businessId > 0 || $businessUuid !== '')) {
            $invoice = Invoice::where('invoice_number', $invoiceNumber)
                ->when($businessId > 0, fn ($q) => $q->where('business_id', $businessId))
                ->when($businessUuid !== '', fn ($q) => $q->whereHas('business', fn ($bq) => $bq->where('uuid', $businessUuid)))
                ->with('business')
                ->first();
        }

        if (! $invoice) {
            return response()->json(['status' => 'ignored', 'reason' => 'no_matching_record']);
        }

        if ($amountKobo <= 0) {
            return response()->json(['message' => 'Invalid payment amount.'], 422);
        }

        $outcome = DB::transaction(function () use ($invoice, $amountKobo, $reference, $data): array {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (Payment::where('business_id', $lockedInvoice->business_id)->where('reference', $reference)->exists()) {
                return ['status' => 'already_processed'];
            }

            try {
                $payment = $this->invoiceService->recordPayment($lockedInvoice, [
                    'amount_kobo' => $amountKobo,
                    'method' => 'bachs',
                    'reference' => $reference,
                    'payer_name' => (string) ($data['customer_email'] ?? 'Bachs Checkout'),
                    'notes' => 'Auto-reconciled via Bachs webhook',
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
        $this->audit->log($invoice->business, null, 'payment.bachs_webhook', $payment, [
            'invoice_number' => $invoice->invoice_number,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ]);

        return response()->json(['status' => 'processed', 'scope' => 'invoice']);
    }
}
