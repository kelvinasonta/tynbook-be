<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Notifications\Mail\ReceiptEmailMail;
use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Receipt;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Shared\Services\PlatformBrand;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailChaserAdapter implements NotificationChannel
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function send(Invoice $invoice, string $recipient, string $message, string $paymentLink, array $options = []): NotificationResult
    {
        $invoice->loadMissing(['customer', 'business']);
        $email = trim((string) ($recipient !== '' ? $recipient : ($invoice->customer?->email ?? '')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return new NotificationResult(
                success: false,
                provider: 'laravel_mail',
                status: ChaserLog::STATUS_FAILED,
                errorMessage: 'Customer email address is missing or invalid.',
            );
        }

        $receipt = ($options['receipt'] ?? null) instanceof Receipt ? $options['receipt'] : null;
        $hasCustomEmail = isset($options['subject'])
            || isset($options['safe_html'])
            || isset($options['attachment_bytes'])
            || ! empty($options['attach_pdf']);

        if ($receipt) {
            $receipt->loadMissing(['payment', 'template']);
            $receiptUrl = (string) ($options['receipt_url'] ?? $paymentLink);
            $subject = (string) ($options['subject'] ?? "Payment Receipt {$receipt->receipt_number} — ".($invoice->business?->name ?? PlatformBrand::name()));
            $safeHtml = (string) ($options['safe_html'] ?? nl2br(e($message), false));
            $pdfBytes = $options['attachment_bytes']
                ?? ($receipt->payment ? app(PdfDocumentService::class)->generateReceiptPdf($receipt->payment, $receipt->template) : '');
            $attachmentName = (string) ($options['attachment_name'] ?? strtolower($receipt->receipt_number).'.pdf');

            Mail::to($email)->send(new ReceiptEmailMail(
                $receipt,
                $subject,
                $safeHtml,
                $receiptUrl,
                (string) $pdfBytes,
                $attachmentName,
            ));
        } elseif ($hasCustomEmail) {
            $subject = (string) ($options['subject'] ?? "Invoice {$invoice->invoice_number} from ".($invoice->business?->name ?? PlatformBrand::name()));
            $safeHtml = (string) ($options['safe_html'] ?? nl2br(e($message), false));
            $pdfBytes = $options['attachment_bytes']
                ?? app(PdfDocumentService::class)->generateInvoicePdf($invoice);
            $attachmentName = (string) ($options['attachment_name'] ?? strtolower($invoice->invoice_number).'.pdf');

            Mail::to($email)->send(new InvoiceEmailMail(
                $invoice,
                $subject,
                $safeHtml,
                (string) $pdfBytes,
                $attachmentName,
            ));
        } else {
            Mail::to($email)->send(new InvoiceChaserMail($invoice, $message, $paymentLink));
        }

        $mailer = (string) config('mail.default', 'log');
        $isLogOnly = in_array($mailer, ['log'], true);

        return new NotificationResult(
            success: true,
            provider: "laravel_mail:{$mailer}",
            status: $isLogOnly ? ChaserLog::STATUS_LOGGED : ChaserLog::STATUS_SENT,
            providerMessageId: 'mail-'.Str::uuid(),
        );
    }
}
