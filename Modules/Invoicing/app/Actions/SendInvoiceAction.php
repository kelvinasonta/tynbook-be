<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Invoicing\Services\InvoiceMistakeGuardService;
use Modules\Invoicing\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class SendInvoiceAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly InvoiceMistakeGuardService $mistakeGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): Invoice|JsonResponse {
        if ($invoice->document_type === Invoice::DOC_INVOICE && $invoice->status === Invoice::STATUS_DRAFT) {
            if (empty($validated['confirm_warnings'])) {
                $guard = $this->mistakeGuard->inspect($business, $invoice);
                if ($guard['has_warnings']) {
                    return response()->json([
                        'code' => 'mistake_guard_warning',
                        'message' => (string) ($guard['warnings'][0]['message'] ?? 'Review invoice warnings before sending.'),
                        'warnings' => $guard['warnings'],
                    ], 409);
                }
            }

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
        }

        try {
            return $this->invoiceService->sendDraftInvoice(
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
}
