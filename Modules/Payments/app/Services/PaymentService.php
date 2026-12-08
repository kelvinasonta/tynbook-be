<?php

namespace Modules\Payments\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Payments\Models\Payment;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class PaymentService
{
    public function __construct(
        private readonly PdfDocumentService $pdfService,
    ) {}

    public function paginateForBusiness(Business $business, ?string $status, string $search, int $perPage): LengthAwarePaginator
    {
        $search = trim($search);

        return Payment::where('business_id', $business->id)
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search) {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped) {
                    $sub->where('reference', 'like', "%{$escaped}%")
                        ->orWhere('payer_name', 'like', "%{$escaped}%")
                        ->orWhereHas('invoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$escaped}%"))
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->where('name', 'like', "%{$escaped}%")
                            ->orWhere('company_name', 'like', "%{$escaped}%"));
                });
            })
            ->with(['invoice:id,uuid,invoice_number,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo', 'customer:id,uuid,name,company_name', 'receipt:id,uuid,payment_id,receipt_number,public_token'])
            ->latest('paid_at')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return array{bytes: string, filename: string}
     */
    public function generateReceiptPdf(Payment $payment, ?DocumentTemplate $template = null): array
    {
        $payment->loadMissing('receipt');
        $bytes = $this->pdfService->generateReceiptPdf($payment, $template);
        $code = $payment->receipt?->receipt_number
            ? strtolower($payment->receipt->receipt_number)
            : 'rct-'.str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT);

        return [
            'bytes' => $bytes,
            'filename' => $code.'.pdf',
        ];
    }
}
