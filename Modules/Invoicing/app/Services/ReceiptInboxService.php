<?php

namespace Modules\Invoicing\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Documents\Services\PdfDocumentService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ReceiptInboxService
{
    public function __construct(
        private readonly PdfDocumentService $pdfService,
    ) {}

    public function paginateForBusiness(Business $business, ?string $invoiceId, string $search, int $perPage): LengthAwarePaginator
    {
        $search = trim($search);

        return Receipt::where('business_id', $business->id)
            ->whereHas('payment', fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED))
            ->when($invoiceId && ctype_digit($invoiceId), fn ($q) => $q->where('invoice_id', (int) $invoiceId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('receipt_number', 'like', "%{$search}%")
                        ->orWhere('payment_reference', 'like', "%{$search}%")
                        ->orWhere('payer_name', 'like', "%{$search}%")
                        ->orWhereHas('invoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$search}%"))
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%"));
                });
            })
            ->with([
                'invoice:id,uuid,invoice_number,public_token,net_payable_kobo,paid_kobo,status',
                'customer:id,uuid,name,company_name,email,phone,tin,address',
                'payment:id,amount_kobo,method,status,reference,payer_name,paid_at,verified_at',
                'template',
            ])
            ->latest('issued_at')
            ->latest('id')
            ->paginate($perPage);
    }

    public function loadDetail(Receipt $receipt): Receipt
    {
        return $receipt->load([
            'business',
            'invoice:id,uuid,invoice_number,public_token,issue_date,due_date,net_payable_kobo,paid_kobo,status',
            'customer',
            'payment.verifier:id,name,email',
            'template',
        ]);
    }

    public function setTemplate(Receipt $receipt, ?int $templateId): Receipt
    {
        $receipt->update(['template_id' => $templateId]);

        return $receipt->fresh(['business', 'invoice', 'customer', 'payment', 'template']);
    }

    /**
     * @return array{bytes: string, filename: string}
     */
    public function generatePdf(Receipt $receipt, ?DocumentTemplate $template = null): array
    {
        $bytes = $this->pdfService->generateReceiptPdf($receipt->payment, $template);

        return [
            'bytes' => $bytes,
            'filename' => strtolower($receipt->receipt_number).'.pdf',
        ];
    }
}
