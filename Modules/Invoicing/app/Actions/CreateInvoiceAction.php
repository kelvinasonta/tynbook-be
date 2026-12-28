<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Contracts\InvoiceCreatorContract;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class CreateInvoiceAction implements InvoiceCreatorContract
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse
     */
    public function execute(
        Business $business,
        Customer $customer,
        User $actor,
        array $validated,
        bool $isQuote,
        ?string $ipAddress = null
    ): array|JsonResponse {
        $requestedMarkSent = ! empty($validated['mark_sent']);
        $requiresSendApproval = false;
        if (! $isQuote && $requestedMarkSent) {
            $requiresSendApproval = $this->approvalWorkflows->findActivePolicy($business, 'invoice.send', 0) !== null;
        }

        $createInput = $validated + ['ip_address' => $ipAddress];
        if ($requiresSendApproval) {
            $createInput['mark_sent'] = false;
        }

        try {
            $invoice = $this->invoiceService->create(
                $business,
                $customer,
                $createInput,
                $actor
            );
        } catch (CreditLimitException $e) {
            return response()->json($e->toPayload(), $e->statusCode);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $approvalGate = null;
        if (! $isQuote && $requestedMarkSent) {
            $gate = $this->approvalWorkflows->evaluateGate(
                $business,
                $actor,
                'invoice.send',
                'invoice',
                $invoice->id,
                "Issue Invoice {$invoice->invoice_number}",
                (int) $invoice->net_payable_kobo,
                "Created by {$actor->name} for ".($customer->company_name ?: $customer->name),
                ['invoice_number' => $invoice->invoice_number],
                $ipAddress
            );
            if ($gate['blocked']) {
                if ($invoice->status !== Invoice::STATUS_DRAFT) {
                    $invoice->update([
                        'status' => Invoice::STATUS_DRAFT,
                        'sent_at' => null,
                    ]);
                }
                $approvalGate = $gate;
            } elseif ($invoice->status === Invoice::STATUS_DRAFT) {
                $invoice = $this->invoiceService->sendDraftInvoice(
                    $invoice,
                    $actor,
                    $validated + ['ip_address' => $ipAddress]
                );
            }
        }

        $invoice->load([
            'customer',
            'template',
            'items',
            'sourceQuote:id,invoice_number,document_type',
            'convertedInvoice:id,invoice_number,status',
            'creditOverrider:id,name,email',
            'creditApprover:id,name,email',
        ]);

        $this->audit->log($business, $actor, 'invoice.created', $invoice, [
            'document_type' => $invoice->document_type,
            'invoice_number' => $invoice->invoice_number,
            'net_payable_kobo' => $invoice->net_payable_kobo,
        ], $ipAddress);

        $payload = ['invoice' => $invoice];
        if ($approvalGate) {
            $enrichedApproval = $this->approvalWorkflows
                ->enrichRequests($business, $actor, collect([$approvalGate['approval_request']]))
                ->first();
            $payload['approval_required'] = true;
            $payload['message'] = $approvalGate['message'];
            $payload['approval_request'] = $enrichedApproval;
        }
        if ($invoice->credit_limit_exceeded) {
            $payload['credit_warning'] = [
                'exceeded' => true,
                'override_used' => (bool) $invoice->credit_override_used,
                'credit_approval_status' => $invoice->credit_approval_status,
                'credit_exposure_at_creation_kobo' => $invoice->credit_exposure_at_creation_kobo,
                'credit_limit_at_creation_kobo' => $invoice->credit_limit_at_creation_kobo,
                'reason' => $invoice->credit_override_reason,
            ];
        }

        return $payload;
    }
}
