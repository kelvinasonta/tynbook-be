<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\FlutterwaveService;
use Modules\Payments\Services\PaymentService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Models\SubscriptionPayment;

class FlutterwaveWebhookController extends Controller
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave,
        private readonly PaystackService $subscriptionActivator,
        private readonly PaymentService $payments,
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
        $meta = is_array($payload['meta_data'] ?? $data['meta'] ?? null)
            ? (array) ($payload['meta_data'] ?? $data['meta'])
            : [];

        // 1. SaaS Subscription Payment reconciliation
        $subPayment = SubscriptionPayment::where('reference', $reference)->first();
        if ($subPayment) {
            if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return response()->json(['status' => 'already_processed']);
            }

            if ($amountKobo < $subPayment->amount_kobo) {
                return response()->json(['message' => 'Amount mismatch.'], 422);
            }

            $updatedBusiness = $this->subscriptionActivator->activateSubscriptionPayment($subPayment, $data);
            $this->audit->log($updatedBusiness, null, 'subscription.flutterwave_webhook', $subPayment, [
                'reference' => $reference,
                'event' => $event,
            ]);

            return response()->json(['status' => 'processed', 'scope' => 'subscription']);
        }

        // 2. Invoice Payment reconciliation
        $invoiceUuid = trim((string) ($meta['invoice_uuid'] ?? ''));
        $invoiceNumber = trim((string) ($meta['invoice_number'] ?? ''));
        $invoice = $invoiceUuid !== ''
            ? Invoice::where('uuid', $invoiceUuid)->with('business')->first()
            : ($invoiceNumber !== '' ? Invoice::where('invoice_number', $invoiceNumber)->with('business')->first() : null);

        if (! $invoice || $amountKobo <= 0) {
            return response()->json(['status' => 'ignored', 'reason' => 'no_matching_record']);
        }

        DB::transaction(function () use ($invoice, $amountKobo, $reference, $data): void {
            if (Payment::where('business_id', $invoice->business_id)->where('reference', $reference)->exists()) {
                return;
            }

            $payment = $this->payments->recordPayment($invoice, [
                'amount_kobo' => $amountKobo,
                'method' => 'flutterwave',
                'reference' => $reference,
                'payer_name' => (string) ($data['customer']['email'] ?? 'Flutterwave Checkout'),
                'notes' => 'Auto-reconciled via Flutterwave webhook',
            ], true);

            $this->audit->log($invoice->business, null, 'payment.flutterwave_webhook', $payment, [
                'invoice_number' => $invoice->invoice_number,
                'amount_kobo' => $amountKobo,
                'reference' => $reference,
            ]);
        });

        return response()->json(['status' => 'processed', 'scope' => 'invoice']);
    }
}
