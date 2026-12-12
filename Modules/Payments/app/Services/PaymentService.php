<?php

namespace Modules\Payments\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Payments\Models\Payment;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        private readonly PdfDocumentService $pdfService,
    ) {}

    public function paginateForBusiness(Business $business, ?string $status, string $search, int $perPage): LengthAwarePaginator
    {
        $search = trim($search);
        $perPage = max(1, min(100, $perPage));

        return Payment::where('business_id', $business->id)
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search) {
                $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
                $q->where(function ($sub) use ($pattern) {
                    $sub->whereRaw("LOWER(COALESCE(reference, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(payer_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('invoice', fn ($iq) => $iq->whereRaw("LOWER(invoice_number) LIKE ? ESCAPE '!'", [$pattern]))
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern]));
                });
            })
            ->with(['invoice:id,uuid,invoice_number,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo', 'customer:id,uuid,name,company_name', 'receipt:id,uuid,payment_id,receipt_number,public_token'])
            ->latest('paid_at')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return array{
     *     total_count: int,
     *     confirmed_count: int,
     *     confirmed_kobo: int,
     *     confirmed_this_month_kobo: int,
     *     pending_count: int,
     *     pending_kobo: int,
     *     rejected_count: int,
     *     rejected_kobo: int
     * }
     */
    public function summaryForBusiness(Business $business): array
    {
        $monthStart = now()->startOfMonth()->toDateTimeString();

        $row = DB::table('payments')
            ->where('business_id', $business->id)
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count', [Payment::STATUS_CONFIRMED])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as confirmed_kobo', [Payment::STATUS_CONFIRMED])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND COALESCE(paid_at, created_at) >= ? THEN amount_kobo ELSE 0 END), 0) as confirmed_this_month_kobo', [Payment::STATUS_CONFIRMED, $monthStart])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [Payment::STATUS_PENDING])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as pending_kobo', [Payment::STATUS_PENDING])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rejected_count', [Payment::STATUS_REJECTED])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as rejected_kobo', [Payment::STATUS_REJECTED])
            ->first();

        return [
            'total_count' => (int) ($row?->total_count ?? 0),
            'confirmed_count' => (int) ($row?->confirmed_count ?? 0),
            'confirmed_kobo' => (int) ($row?->confirmed_kobo ?? 0),
            'confirmed_this_month_kobo' => (int) ($row?->confirmed_this_month_kobo ?? 0),
            'pending_count' => (int) ($row?->pending_count ?? 0),
            'pending_kobo' => (int) ($row?->pending_kobo ?? 0),
            'rejected_count' => (int) ($row?->rejected_count ?? 0),
            'rejected_kobo' => (int) ($row?->rejected_kobo ?? 0),
        ];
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
