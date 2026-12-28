<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class VoidInvoiceAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        ?string $ipAddress = null
    ): Invoice|JsonResponse {
        if ($invoice->status === Invoice::STATUS_VOID) {
            return response()->json(['message' => 'Invoice is already voided.'], 422);
        }

        $gate = $this->approvalWorkflows->evaluateGate(
            $business,
            $actor,
            'invoice.void',
            'invoice',
            $invoice->id,
            "Void Invoice {$invoice->invoice_number}",
            (int) $invoice->net_payable_kobo,
            "Void requested by {$actor->name}",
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

        $wasSent = $invoice->sent_at !== null;

        $voided = DB::transaction(function () use ($invoice): ?Invoice {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (
                $locked->status === Invoice::STATUS_VOID
                || $locked->paid_kobo > 0
                || $locked->credit_note_total_kobo > 0
                || $locked->payments()->where('status', 'confirmed')->exists()
            ) {
                return null;
            }
            $locked->update([
                'status' => Invoice::STATUS_VOID,
                'chaser_paused' => true,
                'scheduled_send_at' => null,
            ]);

            return $locked->fresh();
        });

        if (! $voided) {
            return response()->json(['message' => 'Cannot void an invoice with confirmed payments or issued credit notes.'], 422);
        }

        $this->audit->log($business, $actor, 'invoice.voided', $voided, [
            'invoice_number' => $voided->invoice_number,
        ], $ipAddress);

        if ($wasSent) {
            \Modules\Invoicing\Events\InvoiceVoidedEvent::dispatch($business, $voided, $actor);
        }

        return $voided;
    }
}
