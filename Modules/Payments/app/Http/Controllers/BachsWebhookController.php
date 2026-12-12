<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\BachsService;
use Modules\Payments\Services\PaymentService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Models\SubscriptionPayment;

class BachsWebhookController extends Controller
{
    public function __construct(
        private readonly BachsService $bachs,
        private readonly PaystackService $subscriptionActivator,
        private readonly PaymentService $payments,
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

        // 1. SaaS Subscription Payment reconciliation
        $subPayment = SubscriptionPayment::where('reference', $reference)->first();
        if ($subPayment) {
            if ($subPayment->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return response()->json(['status' => 'already_processed']);
            }

            $amountKobo = (int) ($data['amount'] ?? $data['amount_total'] ?? $subPayment->amount_kobo);
            if ($amountKobo < $subPayment->amount_kobo) {
                return response()->json(['message' => 'Amount mismatch.'], 422);
            }

            $updatedBusiness = $this->subscriptionActivator->activateSubscriptionPayment($subPayment, $data);
            $this->audit->log($updatedBusiness, null, 'subscription.bachs_webhook', $subPayment, [
                'reference' => $reference,
                'event' => $event,
            ]);

            return response()->json(['status' => 'processed', 'scope' => 'subscription']);
        }

        // 2. Invoice Payment reconciliation (when metadata.invoice_number or invoice_uuid is present)
        $invoiceNumber = trim((string) ($metadata['invoice_number'] ?? ''));
        $invoiceUuid = trim((string) ($metadata['invoice_uuid'] ?? ''));
        $invoice = $invoiceUuid !== ''
            ? Invoice::where('uuid', $invoiceUuid)->with('business')->first()
            : ($invoiceNumber !== '' ? Invoice::where('invoice_number', $invoiceNumber)->with('business')->first() : null);

        if (! $invoice) {
            return response()->json(['status' => 'ignored', 'reason' => 'no_matching_record']);
        }

        $amountKobo = (int) ($data['amount'] ?? $data['amount_total'] ?? 0);
        if ($amountKobo <= 0) {
            return response()->json(['message' => 'Invalid payment amount.'], 422);
        }

        DB::transaction(function () use ($invoice, $amountKobo, $reference, $data): void {
            if (Payment::where('business_id', $invoice->business_id)->where('reference', $reference)->exists()) {
                return;
            }

            $payment = $this->payments->recordPayment($invoice, [
                'amount_kobo' => $amountKobo,
                'method' => 'bachs',
                'reference' => $reference,
                'payer_name' => (string) ($data['customer_email'] ?? 'Bachs Checkout'),
                'notes' => 'Auto-reconciled via Bachs webhook',
            ], true);

            $this->audit->log($invoice->business, null, 'payment.bachs_webhook', $payment, [
                'invoice_number' => $invoice->invoice_number,
                'amount_kobo' => $amountKobo,
                'reference' => $reference,
            ]);
        });

        return response()->json(['status' => 'processed', 'scope' => 'invoice']);
    }
}
