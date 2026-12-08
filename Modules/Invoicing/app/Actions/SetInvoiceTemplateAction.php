<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class SetInvoiceTemplateAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        ?int $templateId,
        ?string $ipAddress = null
    ): Invoice {
        $oldTemplateId = $invoice->template_id;
        $invoice->update(['template_id' => $templateId]);
        $fresh = $invoice->fresh(['customer', 'template', 'items', 'payments', 'chaserLogs']);

        if ((int) $oldTemplateId !== (int) $fresh->template_id) {
            $this->audit->log($business, $actor, 'invoice.template_changed', $fresh, [
                'invoice_number' => $fresh->invoice_number,
                'changes' => ['template_id' => ['from' => $oldTemplateId, 'to' => $fresh->template_id]],
            ], $ipAddress);
        }

        return $fresh;
    }
}
