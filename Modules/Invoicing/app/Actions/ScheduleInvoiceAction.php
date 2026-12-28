<?php

namespace Modules\Invoicing\Actions;

use Carbon\Carbon;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class ScheduleInvoiceAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        ?string $scheduledSendAt,
        ?string $ip = null,
    ): Invoice {
        if ($invoice->document_type !== Invoice::DOC_INVOICE || $invoice->status !== Invoice::STATUS_DRAFT) {
            throw new InvalidArgumentException('Only draft invoices can be scheduled or rescheduled.');
        }

        $scheduledAt = ! empty($scheduledSendAt)
            ? Carbon::parse($scheduledSendAt)->utc()
            : null;

        $invoice->update(['scheduled_send_at' => $scheduledAt]);

        $this->audit->log(
            $business,
            $actor,
            $scheduledAt ? 'invoice.scheduled' : 'invoice.schedule_cancelled',
            $invoice,
            [
                'invoice_number' => $invoice->invoice_number,
                'scheduled_send_at' => $scheduledAt?->toIso8601String(),
            ],
            $ip
        );

        return $invoice->fresh([
            'customer',
            'template',
            'items',
            'payments.receipt',
            'chaserLogs.rule',
        ]);
    }
}
