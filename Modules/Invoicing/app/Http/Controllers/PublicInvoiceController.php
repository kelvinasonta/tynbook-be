<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Payments\Actions\SubmitTransferProofAction;
use App\Http\Controllers\Controller;
use Modules\Payments\Http\Requests\SubmitTransferProofRequest;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\PublicInvoiceService;
use Modules\Payments\Services\BachsService;
use Modules\Payments\Services\PaystackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PublicInvoiceController extends Controller
{
    public function __construct(
        private readonly PublicInvoiceService $publicInvoices,
    ) {}

    public function show(string $token): JsonResponse
    {
        return response()->json(
            $this->publicInvoices->getPublicInvoicePayload($token)
        );
    }

    public function showReceipt(string $token): JsonResponse
    {
        return response()->json([
            'receipt' => $this->publicInvoices->getPublicReceipt($token),
        ]);
    }

    public function receiptPdf(string $token): Response
    {
        $pdf = $this->publicInvoices->generatePublicReceiptPdf($token);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$pdf['filename']}\"",
        ]);
    }

    public function submitTransferProof(
        SubmitTransferProofRequest $request,
        string $token,
        SubmitTransferProofAction $action
    ): JsonResponse {
        $invoice = Invoice::where('public_token', $token)->firstOrFail();

        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            return response()->json([
                'message' => 'Convert this quotation or proforma to a formal invoice before submitting transfer proof.',
            ], 422);
        }

        if ($invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            return response()->json([
                'message' => 'This invoice is awaiting owner credit-limit approval and cannot accept transfer proof yet.',
            ], 422);
        }

        if (
            in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)
            || $invoice->credit_approval_status === Invoice::CREDIT_REJECTED
        ) {
            return response()->json(['message' => 'This invoice is already settled or voided.'], 422);
        }

        try {
            $payment = $action->execute($invoice, $request->validated());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'payment' => $payment,
            'message' => 'Transfer proof submitted! The business finance desk will confirm shortly.',
        ], 201);
    }

    public function initializeCheckout(
        Request $request,
        string $token,
        PaystackService $paystack,
        BachsService $bachs,
    ): JsonResponse {
        $invoice = Invoice::where('public_token', $token)
            ->with(['business', 'customer'])
            ->firstOrFail();

        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            return response()->json(['message' => 'Only formal invoices can be paid online.'], 422);
        }

        if (
            in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)
            || $invoice->credit_approval_status === Invoice::CREDIT_REJECTED
            || $invoice->credit_approval_status === Invoice::CREDIT_PENDING
        ) {
            return response()->json(['message' => 'This invoice is not eligible for online payment.'], 422);
        }

        $balanceKobo = (int) $invoice->balance_kobo;
        if ($balanceKobo <= 0) {
            return response()->json(['message' => 'This invoice has no outstanding balance.'], 422);
        }

        $validated = $request->validate([
            'provider' => ['nullable', 'in:paystack,bachs'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $business = $invoice->business;
        $hasPaystack = ! empty($business?->paystack_secret_key);
        $hasBachs = ! empty($business?->bachs_secret_key);
        $requested = $validated['provider'] ?? ($business?->preferred_payment_gateway ?: 'paystack');

        $provider = match (true) {
            $requested === 'bachs' && $hasBachs => 'bachs',
            $requested === 'paystack' && $hasPaystack => 'paystack',
            $hasPaystack => 'paystack',
            $hasBachs => 'bachs',
            default => null,
        };

        if ($provider === null) {
            return response()->json([
                'message' => 'This business has not connected a Paystack or Bachs payment gateway yet.',
            ], 422);
        }

        $payerEmail = trim((string) ($validated['email'] ?? $invoice->customer?->email ?? $business?->email ?? ''));
        if (! filter_var($payerEmail, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'Please enter a valid email address to continue to checkout.',
            ], 422);
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $callbackUrl = "{$frontendBase}/i/{$invoice->public_token}";
        $reference = 'INV-'.strtoupper(Str::random(10)).'-'.$invoice->id;

        try {
            if ($provider === 'bachs') {
                $init = $bachs->initializeCheckout([
                    'secret_key' => (string) $business->bachs_secret_key,
                    'reference' => $reference,
                    'email' => $payerEmail,
                    'customer_name' => $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer'),
                    'amount_kobo' => $balanceKobo,
                    'currency' => $business->currency ?: 'NGN',
                    'callback_url' => $callbackUrl,
                    'cancel_url' => $callbackUrl,
                    'metadata' => [
                        'purpose' => 'invoice_payment',
                        'invoice_uuid' => $invoice->uuid,
                        'invoice_token' => $invoice->public_token,
                        'invoice_number' => $invoice->invoice_number,
                        'business_id' => $business->id,
                        'business_uuid' => $business->uuid,
                    ],
                ]);
                $authUrl = $init['authorization_url'];
            } else {
                $data = $paystack->initializeTransaction([
                    'email' => $payerEmail,
                    'amount' => $balanceKobo,
                    'reference' => $reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'purpose' => 'invoice_payment',
                        'invoice_uuid' => $invoice->uuid,
                        'invoice_token' => $invoice->public_token,
                        'invoice_number' => $invoice->invoice_number,
                        'business_id' => $business->id,
                        'business_uuid' => $business->uuid,
                    ],
                ], (string) $business->paystack_secret_key);
                $authUrl = (string) ($data['authorization_url'] ?? '');
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'provider' => $provider,
            'reference' => $reference,
            'authorization_url' => $authUrl,
        ], 201);
    }
}
