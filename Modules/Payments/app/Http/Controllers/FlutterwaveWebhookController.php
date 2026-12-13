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
use Modules\Payments\Services\FlutterwaveService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Models\SubscriptionPayment;

class FlutterwaveWebhookController extends Controller
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave,
        private readonly PaystackService $subscriptionActivator,
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $verifHash = (string) $request->header('verif-hash', '');
        if (! $this->flutterwave->verifyWebhookHash($verifHash)) {
            return response()->json(['message' => 'Invalid Flutterwave webhook signature.'], 401);
        }

        $payload = $request->json()->all();
        $event = strtolower((string) ($payload['event'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $txStatus = strtolower((string) ($data['status'] ?? ''));

        if ($event !== 'charge.completed' || $txStatus !== 'successful') {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $reference = trim((string) ($data['tx_ref'] ?? ''));
        if ($reference === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'missing_reference']);
        }

        $amountKobo = (int) round(((float) ($data['amount'] ?? 0)) * 100);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($currency !== 'NGN') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $meta = is_array($payload['meta_data'] ?? $data['meta'] ?? null)
            ? (array) ($payload['meta_data'] ?? $data['meta'])
            : [];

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
            $this->audit->log($updatedBusiness, null, 'subscription.flutterwave_webhook', $subPayment, [
                'reference' => $reference,
                'event' => $event,
            ]);

            return response()->json(['status' => 'processed', 'scope' => 'subscription']);
        }

        // 2. Invoice Payment reconciliation
        $invoiceUuid = trim((string) ($meta['invoice_uuid'] ?? ''));
        $invoiceToken = trim((string) ($meta['invoice_token'] ?? ''));
        $invoiceNumber = trim((string) ($meta['invoice_number'] ?? ''));
        $businessId = (int) ($meta['business_id'] ?? 0);
        $businessUuid = trim((string) ($meta['business_uuid'] ?? ''));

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

        if (! $invoice || $amountKobo <= 0) {
            return response()->json(['status' => 'ignored', 'reason' => 'no_matching_record']);
        }

        $outcome = DB::transaction(function () use ($invoice, $amountKobo, $reference, $data): array {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (Payment::where('business_id', $lockedInvoice->business_id)->where('reference', $reference)->exists()) {
                return ['status' => 'already_processed'];
            }

            try {
                $payment = $this->invoiceService->recordPayment($lockedInvoice, [
                    'amount_kobo' => $amountKobo,
                    'method' => 'flutterwave',
                    'reference' => $reference,
                    'payer_name' => (string) ($data['customer']['email'] ?? 'Flutterwave Checkout'),
                    'notes' => 'Auto-reconciled via Flutterwave webhook',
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
        $this->audit->log($invoice->business, null, 'payment.flutterwave_webhook', $payment, [
            'invoice_number' => $invoice->invoice_number,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
        ]);

        return response()->json(['status' => 'processed', 'scope' => 'invoice']);
    }
}
