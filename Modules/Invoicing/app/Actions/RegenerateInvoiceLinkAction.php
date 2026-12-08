<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Str;

class RegenerateInvoiceLinkAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        ?string $ipAddress = null
    ): Invoice {
        $invoice->update([
            'public_token' => Str::random(32),
        ]);

        $this->audit->log($business, $actor, 'invoice.share_link_rotated', $invoice, [
            'invoice_number' => $invoice->invoice_number,
        ], $ipAddress);

        return $invoice->fresh([
            'customer',
            'template',
            'items',
            'sourceQuote',
            'convertedInvoice',
            'creditOverrider:id,name,email',
            'creditApprover:id,name,email',
            'payments',
            'chaserLogs',
        ]);
    }
}
