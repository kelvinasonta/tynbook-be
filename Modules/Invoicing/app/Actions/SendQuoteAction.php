<?php

namespace Modules\Invoicing\Actions;

use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;
use Modules\Documents\Services\PdfDocumentService;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendQuoteAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly PdfDocumentService $pdfService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{quote: Invoice, email_sent: bool}
     */
    public function execute(
        Business $business,
        Invoice $quote,
        User $actor,
        bool $sendEmail,
        ?string $recipientEmail,
        ?string $ipAddress = null
    ): array {
        if ($quote->approval_status !== Invoice::APPROVAL_CONVERTED && $quote->approval_status !== Invoice::APPROVAL_APPROVED) {
            $quote->update([
                'approval_status' => Invoice::APPROVAL_SENT,
                'sent_at' => $quote->sent_at ?? now(),
            ]);
        }

        $emailSent = false;
        if ($sendEmail) {
            $recipient = trim((string) ($recipientEmail ?: $quote->customer?->email));
            if (filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                $emailTpl = $this->templates->defaultForType($business, DocumentTemplate::TYPE_EMAIL);
                $vars = $this->templates->resolveVariables($business, $quote, null, (string) config('app.frontend_url', 'http://localhost:5173'));
                $subject = $this->templates->renderPlainText($emailTpl->email_subject ?: 'Quotation {{invoice_number}} from {{business_name}}', $vars);
                $safeBody = $this->templates->renderSafeHtml($emailTpl->body_template ?: '', $vars);
                $pdfBytes = $this->pdfService->generateInvoicePdf($quote);

                try {
                    Mail::to($recipient)->send(new InvoiceEmailMail(
                        $quote->loadMissing('business'),
                        $subject,
                        $safeBody,
                        $pdfBytes,
                        strtolower($quote->invoice_number).'.pdf',
                        'quote_sent',
                    ));
                    $emailSent = true;
                } catch (Throwable) {
                    // Graceful when local SMTP is unconfigured
                }
            }
        }

        $this->audit->log($business, $actor, 'quote.sent', $quote, [
            'invoice_number' => $quote->invoice_number,
            'email_dispatched' => $emailSent,
        ], $ipAddress);

        return [
            'quote' => $quote->fresh(['customer', 'template', 'items', 'convertedInvoice']),
            'email_sent' => $emailSent,
        ];
    }
}
