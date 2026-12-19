<?php

namespace Modules\Payments\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Services\ReceiptService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class RecordPaymentAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly ReceiptService $receipts,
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
        ?string $frontendUrl = null,
        ?string $ipAddress = null,
    ): array|JsonResponse {
        if (
            $invoice->document_type === Invoice::DOC_INVOICE
            && $invoice->status === Invoice::STATUS_DRAFT
            && $this->approvalWorkflows->findActivePolicy($business, 'invoice.send', (int) $invoice->net_payable_kobo) !== null
        ) {
            return response()->json([
                'code' => 'approval_required',
                'message' => 'This invoice must complete its approval workflow and be issued before payment can be recorded.',
            ], 409);
        }

        $payGate = $this->approvalWorkflows->evaluateGate(
            $business,
            $actor,
            'payment.record',
            'invoice',
            $invoice->id,
            "Record Payment for {$invoice->invoice_number}",
            (int) $validated['amount_kobo'],
            "Payment of {$validated['amount_kobo']} kobo via {$validated['method']}",
            ['invoice_number' => $invoice->invoice_number],
            $ipAddress
        );

        if ($payGate['blocked']) {
            $enriched = $this->approvalWorkflows
                ->enrichRequests($business, $actor, collect([$payGate['approval_request']]))
                ->first();

            return response()->json([
                'code' => 'approval_required',
                'message' => $payGate['message'],
                'approval_request' => $enriched,
            ], 409);
        }

        try {
            $payment = $this->invoiceService->recordPayment(
                $invoice,
                $validated,
                Payment::STATUS_CONFIRMED,
                $actor
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $confirmation = null;
        if ($payment->receipt) {
            $confirmation = $this->receipts->dispatchConfirmations(
                $payment->receipt,
                null,
                null,
                null,
                $frontendUrl,
                $actor,
                $ipAddress
            );
        }

        $this->audit->log($business, $actor, 'payment.recorded', $payment, [
            'invoice_number' => $invoice->invoice_number,
            'amount_kobo' => $payment->amount_kobo,
            'method' => $payment->method,
            'receipt_number' => $payment->receipt?->receipt_number,
        ], $ipAddress);

        $freshInvoice = $invoice->fresh(['customer', 'items', 'payments.receipt']);
        if ($payment->status === Payment::STATUS_CONFIRMED && $freshInvoice && (int) $freshInvoice->balance_kobo > 0) {
            \Modules\Payments\Events\PartialPaymentRecordedEvent::dispatch($business, $freshInvoice, $payment, $frontendUrl);
        }

        return [
            'payment' => $payment->load(['customer:id,name,company_name', 'receipt']),
            'receipt' => $confirmation['receipt'] ?? $payment->receipt,
            'confirmations' => $confirmation['results'] ?? null,
            'invoice' => $freshInvoice,
        ];
    }
}
