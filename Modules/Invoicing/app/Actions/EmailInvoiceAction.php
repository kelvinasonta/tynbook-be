<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class EmailInvoiceAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly DocumentTemplateService $templates,
        private readonly PdfDocumentService $pdfService,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): array|JsonResponse {
        if ($invoice->document_type === Invoice::DOC_INVOICE && $invoice->status === Invoice::STATUS_DRAFT) {
            $invoice->loadMissing('customer');
            $gate = $this->approvalWorkflows->evaluateGate(
                $business,
                $actor,
                'invoice.send',
                'invoice',
                $invoice->id,
                "Issue Invoice {$invoice->invoice_number}",
                (int) $invoice->net_payable_kobo,
                'Client: '.($invoice->customer?->company_name ?: $invoice->customer?->name ?? 'Customer'),
                ['invoice_number' => $invoice->invoice_number],
                $ipAddress
            );

            if ($gate['blocked']) {
                $enriched = $this->approvalWorkflows
                    ->enrichRequests($business, $actor, collect([$gate['approval_request']]))
                    ->first();

                return response()->json([
                    'code' => 'approval_required',
                    'message' => $gate['message'],
                    'approval_request' => $enriched,
                ], 409);
            }

            try {
                $invoice = $this->invoiceService->sendDraftInvoice(
                    $invoice,
                    $actor,
                    $validated + ['ip_address' => $ipAddress]
                );
            } catch (CreditLimitException $e) {
                return response()->json($e->toPayload(), $e->statusCode);
            } catch (InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        $invoice->loadMissing(['customer', 'business', 'template', 'items']);
        $recipient = trim((string) ($validated['recipient_email'] ?? $invoice->customer?->email ?? ''));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'Customer does not have a valid email address.'], 422);
        }

        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl(
            isset($validated['frontend_url']) && is_string($validated['frontend_url'])
                ? $validated['frontend_url']
                : null
        );
        $emailTpl = $this->templates->defaultForType($business, DocumentTemplate::TYPE_EMAIL);
        $vars = $this->templates->resolveVariables($business, $invoice, null, $frontendUrl);

        $subject = $this->templates->renderPlainText(
            ! empty($validated['subject'])
                ? $validated['subject']
                : ($emailTpl->email_subject ?: 'Invoice {{invoice_number}} from {{business_name}}'),
            $vars
        );
        $bodyTemplate = ! empty($validated['message'])
            ? $validated['message']
            : ($emailTpl->body_template ?: 'Hello {{customer_name}}, please find attached {{invoice_number}} for {{amount_due}}. View online: {{payment_link}}');
        $safeBody = $this->templates->renderSafeHtml($bodyTemplate, $vars);
        $pdfBytes = $this->pdfService->generateInvoicePdf($invoice);

        $emailSent = false;
        $mailStatus = ChaserLog::STATUS_SENT;
        $errorMessage = null;
        try {
            Mail::to($recipient)->send(new InvoiceEmailMail(
                $invoice,
                $subject,
                $safeBody,
                $pdfBytes,
                strtolower($invoice->invoice_number).'.pdf'
            ));
            $emailSent = true;
        } catch (Throwable $e) {
            $mailStatus = ChaserLog::STATUS_FAILED;
            $errorMessage = Str::limit($e->getMessage(), 200);
        }

        if ($invoice->status === Invoice::STATUS_DRAFT && $invoice->document_type === Invoice::DOC_INVOICE) {
            $invoice->update([
                'status' => Invoice::STATUS_SENT,
                'sent_at' => now(),
            ]);
            $this->invoiceService->recalculateInvoiceStatus($invoice->fresh());
        } elseif ($invoice->document_type !== Invoice::DOC_INVOICE && $invoice->approval_status === Invoice::APPROVAL_PENDING) {
            $invoice->update([
                'approval_status' => Invoice::APPROVAL_SENT,
                'sent_at' => $invoice->sent_at ?? now(),
            ]);
        }

        ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'chaser_rule_id' => null,
            'channel' => 'email',
            'event_type' => 'invoice_delivery',
            'recipient' => $recipient,
            'message_preview' => $subject,
            'status' => $mailStatus,
            'provider' => config('mail.default', 'smtp'),
            'error_message' => $errorMessage,
            'sent_at' => now(),
        ]);

        $this->audit->log($business, $actor, 'invoice.emailed', $invoice, [
            'recipient' => $recipient,
            'subject' => $subject,
            'email_sent' => $emailSent,
        ], $ipAddress);

        return [
            'invoice' => $invoice->fresh(['customer', 'template', 'items', 'sourceQuote', 'convertedInvoice', 'payments', 'chaserLogs']),
            'email_sent' => $emailSent,
            'recipient' => $recipient,
        ];
    }
}
