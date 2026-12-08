<?php

namespace Modules\Invoicing\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class QuoteQueryService
{
    public function paginateForBusiness(
        Business $business,
        ?string $docType,
        ?string $approvalStatus,
        string $search,
        int $perPage
    ): LengthAwarePaginator {
        $search = trim($search);

        return Invoice::where('business_id', $business->id)
            ->where(function ($q) use ($docType) {
                if ($docType && in_array($docType, [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)) {
                    $q->where('document_type', $docType);
                } else {
                    $q->whereIn('document_type', [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA]);
                }
            })
            ->when($approvalStatus && $approvalStatus !== 'all', fn ($q) => $q->where('approval_status', $approvalStatus))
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
                'convertedInvoice:id,uuid,invoice_number,status,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo',
            ])
            ->latest('issue_date')
            ->latest('id')
            ->paginate($perPage);
    }

    public function loadDetail(Invoice $quote): Invoice
    {
        return $quote->load([
            'customer',
            'template',
            'items',
            'approver:id,uuid,name,email',
            'convertedInvoice:id,uuid,invoice_number,status,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo',
        ]);
    }
}
