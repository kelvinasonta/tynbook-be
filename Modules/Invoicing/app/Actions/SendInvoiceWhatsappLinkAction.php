<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\ChaserService;
use Modules\Shared\Support\SecurityHelpers;

class SendInvoiceWhatsappLinkAction
{
    public function __construct(
        private readonly ChaserService $chasers,
    ) {}

    /**
     * @return array{whatsapp_url: string, message: string}
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        ?string $rawFrontendUrl,
        ?string $customMessage
    ): array {
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl((string) ($rawFrontendUrl ?? ''));

        $defaultTemplate = $invoice->days_overdue > 0
            ? 'Hello {{customer_name}}, friendly follow-up from {{business_name}}: Invoice {{invoice_number}} ({{amount_due}}) was due on {{due_date}}. Kindly settle or upload your transfer proof here: {{payment_link}}'
            : 'Hello {{customer_name}}, please find your invoice {{invoice_number}} from {{business_name}} for {{amount_due}} (due {{due_date}}). View & pay here: {{payment_link}}';

        $template = $customMessage !== null ? $customMessage : $defaultTemplate;
        $rendered = $this->chasers->renderTemplate($template, $invoice, $frontendUrl);
        $url = $this->chasers->buildWhatsappUrl($invoice, $rendered);

        ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'chaser_rule_id' => null,
            'channel' => 'whatsapp',
            'recipient' => $invoice->customer->phone,
            'message_preview' => $rendered,
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'wa_me_link',
            'sent_at' => now(),
        ]);

        return [
            'whatsapp_url' => $url,
            'message' => $rendered,
        ];
    }
}
