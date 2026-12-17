<?php

namespace Modules\Invoicing\Services;

use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Documents\Services\PdfDocumentService;

class PublicInvoiceService
{
    public function __construct(
        private readonly PdfDocumentService $pdfService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getPublicInvoicePayload(string $token): array
    {
        $invoice = Invoice::where('public_token', $token)
            ->select([
                'id',
                'business_id',
                'customer_id',
                'template_id',
                'document_type',
                'invoice_number',
                'public_token',
                'issue_date',
                'due_date',
                'subtotal_kobo',
                'discount_type',
                'discount_value',
                'discount_kobo',
                'early_discount_enabled',
                'early_discount_rate',
                'early_discount_days',
                'early_discount_deadline',
                'early_discount_kobo',
                'early_discount_applied_at',
                'late_fee_enabled',
                'late_fee_type',
                'late_fee_value',
                'late_fee_fixed_kobo',
                'late_fee_grace_days',
                'late_fee_max_kobo',
                'late_fee_kobo',
                'late_fee_applied_at',
                'taxable_subtotal_kobo',
                'non_taxable_subtotal_kobo',
                'zero_rated_subtotal_kobo',
                'exempt_subtotal_kobo',
                'vat_rate',
                'vat_kobo',
                'wht_rate',
                'wht_category',
                'wht_kobo',
                'lpo_number',
                'total_kobo',
                'net_payable_kobo',
                'paid_kobo',
                'status',
                'notes',
                'payment_instructions',
                'einvoice_status',
                'einvoice_irn',
                'einvoice_submitted_at',
                'sent_at',
                'paid_at',
            ])
            ->with([
                'business:id,uuid,name,slug,rc_number,tin,tax_office,email,phone,address,logo_path,brand_color,accent_color,tagline,website,bank_name,account_number,account_name,paystack_payment_link,preferred_payment_gateway,paystack_public_key,paystack_secret_key,bachs_secret_key,vat_registered,einvoice_mode,updated_at',
                'customer:id,name,company_name,tin,address',
                'template',
                'items',
                'payments' => fn ($q) => $q
                    ->select(['id', 'invoice_id', 'amount_kobo', 'method', 'status', 'reference', 'paid_at'])
                    ->whereIn('status', [Payment::STATUS_CONFIRMED, Payment::STATUS_PENDING])
                    ->with('receipt:id,payment_id,receipt_number,public_token')
                    ->latest('paid_at'),
            ])
            ->firstOrFail();

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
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
        $activeTenantGateway = null;
        if ($preferredGateway === 'bachs' && $hasBachs) {
            $activeTenantGateway = 'bachs';
        } elseif ($preferredGateway === 'paystack' && $hasPaystack) {
            $activeTenantGateway = 'paystack';
        } elseif ($hasBachs) {
            $activeTenantGateway = 'bachs';
        } elseif ($hasPaystack) {
            $activeTenantGateway = 'paystack';
        }

        return [
            'invoice' => $invoice,
            'online_payment' => [
                'enabled' => $activeTenantGateway !== null,
                'provider' => $activeTenantGateway,
                'available_providers' => array_values(array_filter([
                    $hasPaystack ? 'paystack' : null,
                    $hasBachs ? 'bachs' : null,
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
                    : 'Verified TynBook ledger record. Not yet cleared by an external government MBS portal.',
            ],
        ];
    }

    public function getPublicReceipt(string $token): Receipt
    {
        return Receipt::where('public_token', $token)
            ->whereHas('payment', fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED))
            ->with([
                'business:id,uuid,name,slug,rc_number,tin,email,phone,address,logo_path,brand_color,accent_color,tagline,website,bank_name,account_number,account_name,updated_at',
                'customer:id,name,company_name,tin,address',
                'invoice:id,invoice_number,public_token,issue_date,due_date,net_payable_kobo,paid_kobo,status',
                'payment:id,amount_kobo,method,status,reference,payer_name,paid_at,verified_at',
                'template',
            ])
            ->firstOrFail();
    }

    /**
     * @return array{bytes: string, filename: string}
     */
    public function generatePublicReceiptPdf(string $token): array
    {
        $receipt = Receipt::where('public_token', $token)
            ->whereHas('payment', fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED))
            ->with(['payment', 'template'])
            ->firstOrFail();

        return [
            'bytes' => $this->pdfService->generateReceiptPdf($receipt->payment, $receipt->template),
            'filename' => strtolower($receipt->receipt_number).'.pdf',
        ];
    }
}
