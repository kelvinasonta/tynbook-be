<?php

namespace Modules\Payments\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Payments\Actions\QueryPaymentsAction;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;

class PaymentService
{
    public function __construct(
        private readonly PdfDocumentService $pdfService,
        private readonly QueryPaymentsAction $queryPayments,
    ) {}

    public function paginateForBusiness(Business $business, ?string $status, string $search, int $perPage): LengthAwarePaginator
    {
        return $this->queryPayments->paginate($business, $status, $search, $perPage);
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
        return $this->queryPayments->summary($business);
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
