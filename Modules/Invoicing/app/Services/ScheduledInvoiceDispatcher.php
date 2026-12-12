<?php

namespace Modules\Invoicing\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Invoicing\Actions\EmailInvoiceAction;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Throwable;

class ScheduledInvoiceDispatcher
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly EmailInvoiceAction $emailInvoiceAction,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Dispatch all due scheduled draft invoices.
     *
     * @return array{processed: int, sent: int, emailed: int, held: int, failed: int}
     */
    public function dispatchDue(?string $frontendUrl = null, int $limit = 100): array
    {
        $stats = [
            'processed' => 0,
            'sent' => 0,
            'emailed' => 0,
            'held' => 0,
            'failed' => 0,
        ];

        $dueInvoices = Invoice::query()
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_DRAFT)
            ->whereNotNull('scheduled_send_at')
            ->where('scheduled_send_at', '<=', now())
            ->with(['business.owner', 'customer'])
            ->orderBy('scheduled_send_at')
            ->limit($limit)
            ->get();

        foreach ($dueInvoices as $invoice) {
            $stats['processed']++;
            $scheduledFor = $invoice->scheduled_send_at?->toIso8601String();
            $business = $invoice->business;
            $actor = $business?->owner;

            if (! $business || ! $actor) {
                $invoice->update(['scheduled_send_at' => null]);
                $stats['failed']++;
                Log::warning('Scheduled invoice skipped: missing business or owner', [
                    'invoice_id' => $invoice->id,
                ]);
                continue;
            }

            try {
                // Evaluate approval workflow gate before issuing
                $gate = $this->approvalWorkflows->evaluateGate(
                    $business,
                    $actor,
                    'invoice.send',
                    'invoice',
                    $invoice->id,
                    "Issue Scheduled Invoice {$invoice->invoice_number}",
                    (int) $invoice->net_payable_kobo,
                    'Scheduled send for '.($invoice->customer?->company_name ?: $invoice->customer?->name ?? 'Customer'),
                    ['invoice_number' => $invoice->invoice_number, 'scheduled_send_at' => $scheduledFor],
                    null
                );

                if ($gate['blocked']) {
                    $invoice->update(['scheduled_send_at' => null]);
                    $this->audit->log($business, $actor, 'invoice.scheduled_send_held', $invoice, [
                        'invoice_number' => $invoice->invoice_number,
                        'reason' => 'approval_required',
                        'scheduled_for' => $scheduledFor,
                    ]);
                    $stats['held']++;
                    continue;
                }

                $sentInvoice = $this->invoiceService->sendDraftInvoice($invoice, $actor);

                // If credit-limit policy held the draft for owner approval, clear schedule so it doesn't loop
                if ($sentInvoice->status === Invoice::STATUS_DRAFT) {
                    $sentInvoice->update(['scheduled_send_at' => null]);
                    $this->audit->log($business, $actor, 'invoice.scheduled_send_held', $sentInvoice, [
                        'invoice_number' => $sentInvoice->invoice_number,
                        'reason' => 'credit_approval_pending',
                        'scheduled_for' => $scheduledFor,
                    ]);
                    $stats['held']++;
                    continue;
                }

                $stats['sent']++;

                // Dispatch customer email with PDF attachment if email channel is enabled and customer has valid email
                $channels = is_array($sentInvoice->chaser_channels) && count($sentInvoice->chaser_channels) > 0
                    ? $sentInvoice->chaser_channels
                    : ['email'];
                $emailDispatched = false;
                $recipientEmail = trim((string) ($sentInvoice->customer?->email ?? ''));

                if (in_array('email', $channels, true) && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    $emailResult = $this->emailInvoiceAction->execute(
                        $business,
                        $sentInvoice,
                        $actor,
                        array_filter([
                            'recipient_email' => $recipientEmail,
                            'frontend_url' => $frontendUrl,
                        ], static fn ($v) => $v !== null && $v !== ''),
                        null
                    );

                    if (! ($emailResult instanceof JsonResponse) && ! empty($emailResult['email_sent'])) {
                        $emailDispatched = true;
                        $stats['emailed']++;
                    }
                }

                $this->audit->log($business, $actor, 'invoice.scheduled_sent', $sentInvoice, [
                    'invoice_number' => $sentInvoice->invoice_number,
                    'scheduled_for' => $scheduledFor,
                    'email_dispatched' => $emailDispatched,
                    'recipient_email' => $recipientEmail ?: null,
                ]);
            } catch (CreditLimitException|InvalidArgumentException $e) {
                // Terminal business-rule failure: clear scheduled_send_at so it does not retry infinitely
                $invoice->update(['scheduled_send_at' => null]);
                $stats['failed']++;
                $this->audit->log($business, $actor, 'invoice.scheduled_send_failed', $invoice, [
                    'invoice_number' => $invoice->invoice_number,
                    'scheduled_for' => $scheduledFor,
                    'error' => $e->getMessage(),
                ]);
                Log::warning('Scheduled invoice dispatch blocked by business rule', [
                    'invoice_id' => $invoice->id,
                    'error' => $e->getMessage(),
                ]);
            } catch (Throwable $e) {
                $stats['failed']++;
                Log::error('Scheduled invoice dispatch error', [
                    'invoice_id' => $invoice->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }
}
