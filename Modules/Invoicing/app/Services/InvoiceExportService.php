<?php

namespace Modules\Invoicing\Services;

use App\Jobs\GenerateExportJob;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\ExportJob;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceExportService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *   format?: string,
     *   status?: string,
     *   search?: string,
     *   date_from?: string,
     *   date_to?: string,
     *   sort?: string,
     * }  $options
     */
    public function export(
        Business $business,
        User $actor,
        array $options,
        ?string $ip = null
    ): StreamedResponse|BinaryFileResponse|JsonResponse {
        $format = ($options['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        $status = (string) ($options['status'] ?? 'all');
        $dateFrom = trim((string) ($options['date_from'] ?? ''));
        $dateTo = trim((string) ($options['date_to'] ?? ''));

        $threshold = max(1, (int) config('exports.sync_threshold', 1000));
        $matchingCount = $this->buildFilteredQuery($business, $options)->count();

        if ($matchingCount > $threshold) {
            $exportJob = ExportJob::create([
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'resource' => 'invoices',
                'format' => $format,
                'status' => ExportJob::STATUS_QUEUED,
                'filters' => $options,
                'row_count' => $matchingCount,
            ]);

            GenerateExportJob::dispatch($exportJob->id);

            $this->audit->log($business, $actor, "export.invoices_{$format}_queued", $exportJob, [
                'format' => $format,
                'status' => $status,
                'date_from' => $dateFrom !== '' ? $dateFrom : null,
                'date_to' => $dateTo !== '' ? $dateTo : null,
                'count' => $matchingCount,
            ], $ip);

            return response()->json([
                'queued' => true,
                'message' => "Large export queued ({$matchingCount} invoices). We'll notify you as soon as it's ready to download.",
                'export_job' => $exportJob,
            ], 202);
        }

        $payload = $this->buildPayload($business, $options);

        $this->audit->log($business, $actor, "export.invoices_{$format}", null, [
            'format' => $format,
            'status' => $status,
            'date_from' => $dateFrom !== '' ? $dateFrom : null,
            'date_to' => $dateTo !== '' ? $dateTo : null,
            'count' => count($payload['rows']),
        ], $ip);

        if ($format === 'xlsx') {
            return SpreadsheetExporter::downloadXlsx($payload['filename'], $payload['sheetName'], $payload['headers'], $payload['rows']);
        }

        return SpreadsheetExporter::downloadCsv($payload['filename'], $payload['headers'], $payload['rows']);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{headers: list<string>, rows: list<list<string>>, filename: string, sheetName: string}
     */
    public function buildPayload(Business $business, array $options): array
    {
        $format = ($options['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        $status = (string) ($options['status'] ?? 'all');
        $sort = (string) ($options['sort'] ?? 'newest');

        $query = $this->buildFilteredQuery($business, $options)
            ->with('customer:id,name,company_name,email,tin');

        match ($sort) {
            'due_asc' => $query->orderBy('due_date', 'asc')->orderByDesc('id'),
            'balance_desc' => $query->orderByRaw('(net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0) - paid_kobo) DESC')->orderByDesc('id'),
            'invoice_asc' => $query->orderBy('invoice_number', 'asc'),
            default => $query->orderByDesc('issue_date')->orderByDesc('id'),
        };

        $headers = [
            'Invoice Number',
            'Customer',
            'Customer Email',
            'Customer TIN',
            'Issue Date',
            'Due Date',
            'Status',
            'Disputed',
            'Credit Approval Status',
            'LPO Number',
            'Subtotal (NGN)',
            'Discount (NGN)',
            'VAT (NGN)',
            'WHT Deducted (NGN)',
            'WHT Credit Note',
            'Late Fee (NGN)',
            'Net Payable (NGN)',
            'Paid (NGN)',
            'Balance Due (NGN)',
            'Days Overdue',
        ];

        $rows = [];
        $query->chunk(250, function ($chunk) use (&$rows): void {
            foreach ($chunk as $inv) {
                $rows[] = [
                    SecurityHelpers::sanitizeCsvCell($inv->invoice_number),
                    SecurityHelpers::sanitizeCsvCell($inv->customer?->company_name ?: $inv->customer?->name),
                    SecurityHelpers::sanitizeCsvCell($inv->customer?->email ?? ''),
                    SecurityHelpers::sanitizeCsvCell($inv->customer?->tin ?? ''),
                    $inv->issue_date?->format('Y-m-d') ?? '',
                    $inv->due_date?->format('Y-m-d') ?? '',
                    (string) $inv->status,
                    $inv->is_disputed ? 'Yes' : 'No',
                    (string) ($inv->credit_approval_status ?? ''),
                    SecurityHelpers::sanitizeCsvCell($inv->lpo_number ?? ''),
                    number_format($inv->subtotal_kobo / 100, 2, '.', ''),
                    number_format($inv->discount_kobo / 100, 2, '.', ''),
                    number_format($inv->vat_kobo / 100, 2, '.', ''),
                    number_format($inv->wht_kobo / 100, 2, '.', ''),
                    SecurityHelpers::sanitizeCsvCell($inv->wht_credit_note_number ?? ''),
                    number_format($inv->late_fee_kobo / 100, 2, '.', ''),
                    number_format($inv->net_payable_kobo / 100, 2, '.', ''),
                    number_format($inv->paid_kobo / 100, 2, '.', ''),
                    number_format($inv->balance_kobo / 100, 2, '.', ''),
                    (string) $inv->days_overdue,
                ];
            }
        });

        $date = now()->format('Y-m-d');
        $suffix = $status !== 'all' ? "-{$status}" : '';
        $filename = PlatformBrand::slug()."-invoices{$suffix}-{$date}.{$format}";

        return [
            'headers' => $headers,
            'rows' => $rows,
            'filename' => $filename,
            'sheetName' => 'Invoices',
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function buildFilteredQuery(Business $business, array $options): Builder
    {
        $status = (string) ($options['status'] ?? 'all');
        $search = trim((string) ($options['search'] ?? ''));
        $dateFrom = trim((string) ($options['date_from'] ?? ''));
        $dateTo = trim((string) ($options['date_to'] ?? ''));

        $query = Invoice::query()
            ->where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE);

        $allowedStatuses = [
            Invoice::STATUS_DRAFT,
            Invoice::STATUS_SENT,
            Invoice::STATUS_PARTIAL,
            Invoice::STATUS_PAID,
            Invoice::STATUS_OVERDUE,
            Invoice::STATUS_VOID,
        ];
        if (in_array($status, $allowedStatuses, true)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('invoice_number', 'like', $like)
                    ->orWhere('lpo_number', 'like', $like)
                    ->orWhereHas('customer', function (Builder $cq) use ($like): void {
                        $cq->where('name', 'like', $like)
                            ->orWhere('company_name', 'like', $like);
                    });
            });
        }

        if ($dateFrom !== '') {
            $query->whereDate('issue_date', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('issue_date', '<=', $dateTo);
        }

        return $query;
    }
}
