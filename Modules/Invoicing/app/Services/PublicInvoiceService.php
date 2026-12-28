<?php

namespace Modules\Invoicing\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Invoicing\Actions\QueryPublicInvoiceAction;
use Modules\Invoicing\Data\PublicCheckoutData;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Actions\SubmitTransferProofAction;
use Modules\Payments\Models\Receipt;
use Modules\Payments\Services\BachsService;
use Modules\Payments\Services\FlutterwaveService;
use Modules\Payments\Services\PaystackService;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use RuntimeException;

class PublicInvoiceService
{
    public function __construct(
        private readonly QueryPublicInvoiceAction $queries,
        private readonly PdfDocumentService $pdfService,
        private readonly SubmitTransferProofAction $submitTransferProofAction,
        private readonly PaystackService $paystack,
        private readonly BachsService $bachs,
        private readonly FlutterwaveService $flutterwave,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getPublicInvoicePayload(string $token): array
    {
        $invoice = $this->queries->findPublicInvoiceByToken($token);

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $hashSource = implode('|', [
            $invoice->invoice_number,
            $invoice->business?->tin ?? '',
            $invoice->issue_date?->format('Y-m-d') ?? '',
            (string) $invoice->net_payable_kobo,
            $invoice->public_token,
        ]);

        $biz = $invoice->business;
        $preferredGateway = $biz?->preferred_payment_gateway ?: 'paystack';
        $hasPaystack = ! empty($biz?->paystack_secret_key);
        $hasBachs = ! empty($biz?->bachs_secret_key);
        $hasFlutterwave = ! empty($biz?->flutterwave_secret_key);

        if ($biz !== null) {
            unset($biz->paystack_secret_key, $biz->bachs_secret_key, $biz->flutterwave_secret_key);
        }

        $activeTenantGateway = null;
        if ($preferredGateway === 'flutterwave' && $hasFlutterwave) {
            $activeTenantGateway = 'flutterwave';
        } elseif ($preferredGateway === 'bachs' && $hasBachs) {
            $activeTenantGateway = 'bachs';
        } elseif ($preferredGateway === 'paystack' && $hasPaystack) {
            $activeTenantGateway = 'paystack';
        } elseif ($hasPaystack) {
            $activeTenantGateway = 'paystack';
        } elseif ($hasBachs) {
            $activeTenantGateway = 'bachs';
        } elseif ($hasFlutterwave) {
            $activeTenantGateway = 'flutterwave';
        }

        return [
            'invoice' => $invoice,
            'online_payment' => [
                'enabled' => $activeTenantGateway !== null,
                'provider' => $activeTenantGateway,
                'available_providers' => array_values(array_filter([
                    $hasPaystack ? 'paystack' : null,
                    $hasBachs ? 'bachs' : null,
                    $hasFlutterwave ? 'flutterwave' : null,
                ])),
            ],
            'authenticity' => [
                'verified_record' => true,
                'verification_url' => "{$frontendBase}/i/{$invoice->public_token}",
                'document_hash' => hash('sha256', $hashSource),
                'issuer_name' => $invoice->business?->name,
                'issuer_tin' => $invoice->business?->tin,
                'issuer_rc_number' => $invoice->business?->rc_number,
                'einvoice_status' => $invoice->einvoice_status ?? Invoice::EINVOICE_NOT_SUBMITTED,
                'einvoice_irn' => $invoice->einvoice_irn,
                'official_government_clearance' => $invoice->einvoice_status === Invoice::EINVOICE_CLEARED && ! empty($invoice->einvoice_irn),
                'verification_note' => $invoice->einvoice_irn
                    ? "Issued & cleared with e-invoice reference {$invoice->einvoice_irn}."
                    : 'Verified '.PlatformBrand::name().' ledger record. Not yet cleared by an external government MBS portal.',
            ],
        ];
    }

    public function getPublicReceipt(string $token): Receipt
    {
        return $this->queries->findConfirmedReceipt($token);
    }

    /**
     * @return array{bytes: string, filename: string}
     */
    public function generatePublicReceiptPdf(string $token): array
    {
        $receipt = $this->queries->findConfirmedReceiptForPdf($token);

        return [
            'bytes' => $this->pdfService->generateReceiptPdf($receipt->payment, $receipt->template),
            'filename' => strtolower($receipt->receipt_number).'.pdf',
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function submitTransferProof(string $token, array $validated): JsonResponse
    {
        $invoice = $this->queries->findForTransferProof($token);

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
            $payment = $this->submitTransferProofAction->execute($invoice, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'payment' => $payment,
            'message' => 'Transfer proof submitted! The business finance desk will confirm shortly.',
        ], 201);
    }

    public function initializeCheckout(string $token, PublicCheckoutData $data): JsonResponse
    {
        $invoice = $this->queries->findForCheckout($token);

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

        $business = $invoice->business;
        $hasPaystack = ! empty($business?->paystack_secret_key);
        $hasBachs = ! empty($business?->bachs_secret_key);
        $hasFlutterwave = ! empty($business?->flutterwave_secret_key);
        $requested = $data->provider ?? ($business?->preferred_payment_gateway ?: 'paystack');

        $provider = match (true) {
            $requested === 'flutterwave' && $hasFlutterwave => 'flutterwave',
            $requested === 'bachs' && $hasBachs => 'bachs',
            $requested === 'paystack' && $hasPaystack => 'paystack',
            $hasPaystack => 'paystack',
            $hasBachs => 'bachs',
            $hasFlutterwave => 'flutterwave',
            default => null,
        };

        if ($provider === null) {
            return response()->json([
                'message' => 'This business has not connected a Paystack, Flutterwave, or Bachs payment gateway yet.',
            ], 422);
        }

        $payerEmail = trim((string) ($data->email ?? $invoice->customer?->email ?? $business?->email ?? ''));
        if (! filter_var($payerEmail, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'Please enter a valid email address to continue to checkout.',
            ], 422);
        }

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $callbackUrl = "{$frontendBase}/i/{$invoice->public_token}";
        $reference = 'INV-'.strtoupper(Str::random(10)).'-'.$invoice->id;
        $secrets = [
            (string) $business->paystack_secret_key,
            (string) $business->bachs_secret_key,
            (string) $business->flutterwave_secret_key,
        ];

        try {
            if ($provider === 'flutterwave') {
                $init = $this->flutterwave->initializeCheckout([
                    'secret_key' => (string) $business->flutterwave_secret_key,
                    'reference' => $reference,
                    'email' => $payerEmail,
                    'customer_name' => $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer'),
                    'amount_kobo' => $balanceKobo,
                    'currency' => $business->currency ?: 'NGN',
                    'callback_url' => $callbackUrl,
                    'brand_title' => $business->name ?: PlatformBrand::name().' Billing',
                    'description' => "Invoice {$invoice->invoice_number}",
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
            } elseif ($provider === 'bachs') {
                $init = $this->bachs->initializeCheckout([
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
                $resp = $this->paystack->initializeTransaction([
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
                $authUrl = (string) ($resp['authorization_url'] ?? '');
            }
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
            ], 502);
        }

        return response()->json([
            'provider' => $provider,
            'reference' => $reference,
            'authorization_url' => $authUrl,
        ], 201);
    }
}
