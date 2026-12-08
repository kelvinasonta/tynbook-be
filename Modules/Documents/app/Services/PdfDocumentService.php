<?php

namespace Modules\Documents\Services;

use Modules\Documents\Services\DocumentTemplateService;
use Modules\Documents\Services\QrCodeService;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Support\SecurityHelpers;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;

class PdfDocumentService
{
    private const ALLOWED_LOGO_MIMES = [
        'image/png',
        'image/jpeg',
        'image/webp',
    ];

    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly QrCodeService $qrCodes,
    ) {}

    public function generateInvoicePdf(Invoice $invoice, ?DocumentTemplate $template = null): string
    {
        $invoice->loadMissing(['business', 'customer', 'items', 'payments']);
        $business = $invoice->business;

        $defaultType = match ($invoice->document_type) {
            Invoice::DOC_QUOTATION => DocumentTemplate::TYPE_QUOTATION,
            Invoice::DOC_PROFORMA => DocumentTemplate::TYPE_PROFORMA,
            default => DocumentTemplate::TYPE_INVOICE,
        };

        $resolvedTemplate = $template
            ?? $invoice->template
            ?? $this->templates->defaultForType($business, $defaultType);

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $publicToken = trim((string) ($invoice->public_token ?? ''));
        $verifyUrl = $publicToken !== '' ? "{$frontendBase}/i/{$publicToken}" : null;

        $html = view('documents.pdf', [
            'mode' => 'invoice',
            'template' => $resolvedTemplate,
            'business' => $business,
            'invoice' => $invoice,
            'payment' => null,
            'receipt' => null,
            'logoDataUri' => $this->logoDataUri($business, $resolvedTemplate->show_logo),
            'qrDataUri' => $verifyUrl !== null ? $this->qrCodes->pngDataUri($verifyUrl, 3) : null,
            'verificationUrl' => $verifyUrl,
        ])->render();

        return $this->renderPdfBytes($html);
    }

    public function generateReceiptPdf(Payment $payment, ?DocumentTemplate $template = null): string
    {
        $payment->loadMissing(['business', 'customer', 'invoice.items', 'receipt.template']);
        $business = $payment->business;
        $receipt = $payment->receipt;

        $resolvedTemplate = $template
            ?? $receipt?->template
            ?? $this->templates->defaultForType($business, DocumentTemplate::TYPE_RECEIPT);

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $receiptToken = trim((string) ($receipt?->public_token ?? ''));
        $verifyUrl = $receiptToken !== '' ? "{$frontendBase}/r/{$receiptToken}" : null;

        $html = view('documents.pdf', [
            'mode' => 'receipt',
            'template' => $resolvedTemplate,
            'business' => $business,
            'invoice' => $payment->invoice,
            'payment' => $payment,
            'receipt' => $receipt,
            'logoDataUri' => $this->logoDataUri($business, $resolvedTemplate->show_logo),
            'qrDataUri' => $verifyUrl !== null ? $this->qrCodes->pngDataUri($verifyUrl, 3) : null,
            'verificationUrl' => $verifyUrl,
        ])->render();

        return $this->renderPdfBytes($html);
    }

    private function renderPdfBytes(string $html): string
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    private function logoDataUri(Business $business, bool $showLogo): ?string
    {
        if (! $showLogo || empty($business->logo_path)) {
            return null;
        }

        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
        if (! $disk->exists($business->logo_path)) {
            return null;
        }

        $bytes = $disk->get($business->logo_path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $mime = (string) ($disk->mimeType($business->logo_path) ?: '');
        if (! in_array($mime, self::ALLOWED_LOGO_MIMES, true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
