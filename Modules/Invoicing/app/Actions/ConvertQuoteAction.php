<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Invoicing\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class ConvertQuoteAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly EntitlementService $entitlements,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse
     */
    public function execute(
        Business $business,
        Invoice $quote,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): array|JsonResponse {
        if (! $this->entitlements->canCreateInvoice($business)) {
            $planName = (string) ($this->entitlements->planFor($business)['name'] ?? 'Starter');

            return response()->json([
                'message' => "Monthly invoice limit reached on your {$planName} plan. Upgrade your plan for higher limits.",
            ], 402);
        }

        $gate = $this->approvalWorkflows->evaluateGate(
            $business,
            $actor,
            'quote.convert',
            'quote',
            $quote->id,
            "Convert {$quote->document_type} {$quote->invoice_number} to Invoice",
            (int) $quote->net_payable_kobo,
            "Conversion requested by {$actor->name}",
            ['quote_number' => $quote->invoice_number],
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
            $invoice = $this->invoiceService->convertQuoteToInvoice(
                $quote,
                $actor,
                $validated + ['ip_address' => $ipAddress]
            );
        } catch (CreditLimitException $e) {
            return response()->json($e->toPayload(), $e->statusCode);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->log($business, $actor, 'quote.converted', $quote, [
            'quote_number' => $quote->invoice_number,
            'converted_invoice_id' => $invoice->id,
            'converted_invoice_number' => $invoice->invoice_number,
        ], $ipAddress);

        return [
            'quote' => $quote->fresh(['customer', 'items', 'convertedInvoice:id,invoice_number,status']),
            'invoice' => $invoice,
        ];
    }
}
