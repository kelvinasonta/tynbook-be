<?php

namespace Modules\Invoicing\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\ApprovalRequest;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceQueryService
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly PdfDocumentService $pdfService,
        private readonly TenantDatabaseManager $tenantDb,
    ) {}

    public function paginateForBusiness(
        Business $business,
        ?string $docType,
        ?string $status,
        ?string $creditApprovalStatus,
        string $search,
        int $perPage
    ): LengthAwarePaginator {
        $search = trim($search);

        return Invoice::where('business_id', $business->id)
            ->when($docType && $docType !== 'all', fn ($q) => $q->where('document_type', $docType))
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($creditApprovalStatus && $creditApprovalStatus !== 'all', fn ($q) => $q->where('credit_approval_status', $creditApprovalStatus))
            ->when($search !== '', function ($q) use ($search) {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped) {
                    $sub->where('invoice_number', 'like', "%{$escaped}%")
                        ->orWhere('lpo_number', 'like', "%{$escaped}%")
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->where('name', 'like', "%{$escaped}%")
                            ->orWhere('company_name', 'like', "%{$escaped}%"));
                });
            })
            ->with([
                'customer:id,uuid,name,company_name,phone,email',
                'sourceQuote:id,uuid,invoice_number,document_type',
                'convertedInvoice:id,uuid,invoice_number,status',
            ])
            ->withExists([
                'chaserLogs as was_digitally_sent' => fn ($q) => $q->whereIn('status', ['sent', 'delivered', 'read', 'queued']),
            ])
            ->latest('issue_date')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return array{
     *   invoice: Invoice,
     *   approval_requests: Collection<int, mixed>,
     *   active_approval: mixed
     * }
     */
    public function loadDetailWithApprovals(Business $business, Invoice $invoice, User $user): array
    {
        $invoice->load([
            'customer',
            'template',
            'items',
            'milestones',
            'creditNotes',
            'sourceQuote:id,uuid,invoice_number,document_type,approval_status',
            'convertedInvoice:id,uuid,invoice_number,status,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo',
            'creditOverrider:id,uuid,name,email',
            'creditApprover:id,uuid,name,email',
            'payments' => fn ($q) => $q->with('receipt:id,payment_id,receipt_number,public_token')->latest('paid_at'),
            'chaserLogs' => fn ($q) => $q->latest('sent_at'),
        ]);

        $invoice->setAttribute(
            'was_digitally_sent',
            $invoice->chaserLogs->contains(fn ($log) => in_array($log->status, ['sent', 'delivered', 'read', 'queued'], true))
        );

        $approvalRequests = $this->tenantDb->runForBusiness($business, function () use ($invoice) {
            return ApprovalRequest::query()
                ->whereIn('subject_type', ['invoice', 'quote'])
                ->where('subject_id', $invoice->id)
                ->with('steps')
                ->latest('id')
                ->get();
        });

        $enrichedApprovals = $this->approvalWorkflows->enrichRequests($business, $user, $approvalRequests);

        return [
            'invoice' => $invoice,
            'approval_requests' => $enrichedApprovals,
            'active_approval' => $enrichedApprovals->first(),
        ];
    }

    /**
     * @return array{bytes: string, filename: string}
     */
    public function generatePdf(Invoice $invoice, ?DocumentTemplate $template = null): array
    {
        return [
            'bytes' => $this->pdfService->generateInvoicePdf($invoice, $template),
            'filename' => strtolower($invoice->invoice_number).'.pdf',
        ];
    }

    public function streamCsvExport(Business $business): StreamedResponse
    {
        $filename = PlatformBrand::slug().'-invoices-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($business): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Invoice Number',
                'Customer',
                'Customer TIN',
                'Issue Date',
                'Due Date',
                'Status',
                'Disputed',
                'Subtotal (NGN)',
                'VAT (NGN)',
                'WHT Deducted (NGN)',
                'WHT Credit Note',
                'Net Payable (NGN)',
                'Paid (NGN)',
                'Balance Due (NGN)',
            ]);

            Invoice::where('business_id', $business->id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->select([
                    'id',
                    'business_id',
                    'customer_id',
                    'invoice_number',
                    'issue_date',
                    'due_date',
                    'status',
                    'is_disputed',
                    'subtotal_kobo',
                    'vat_kobo',
                    'wht_kobo',
                    'wht_credit_note_number',
                    'net_payable_kobo',
                    'early_discount_kobo',
                    'late_fee_kobo',
                    'credit_note_total_kobo',
                    'paid_kobo',
                ])
                ->with('customer:id,name,company_name,tin')
                ->orderByDesc('issue_date')
                ->orderByDesc('id')
                ->chunk(200, function ($invoices) use ($out): void {
                    foreach ($invoices as $inv) {
                        fputcsv($out, [
                            SecurityHelpers::sanitizeCsvCell($inv->invoice_number),
                            SecurityHelpers::sanitizeCsvCell($inv->customer?->company_name ?: $inv->customer?->name),
                            SecurityHelpers::sanitizeCsvCell($inv->customer?->tin ?? ''),
                            $inv->issue_date?->format('Y-m-d'),
                            $inv->due_date?->format('Y-m-d'),
                            $inv->status,
                            $inv->is_disputed ? 'Yes' : 'No',
                            number_format($inv->subtotal_kobo / 100, 2, '.', ''),
                            number_format($inv->vat_kobo / 100, 2, '.', ''),
                            number_format($inv->wht_kobo / 100, 2, '.', ''),
                            SecurityHelpers::sanitizeCsvCell($inv->wht_credit_note_number ?? ''),
                            number_format($inv->net_payable_kobo / 100, 2, '.', ''),
                            number_format($inv->paid_kobo / 100, 2, '.', ''),
                            number_format($inv->balance_kobo / 100, 2, '.', ''),
                        ]);
                    }
                });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
