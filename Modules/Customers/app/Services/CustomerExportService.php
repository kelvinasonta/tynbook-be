<?php

namespace Modules\Customers\Services;

use App\Jobs\GenerateExportJob;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\ExportJob;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerExportService
{
    public const AVAILABLE_COLUMNS = [
        'name' => 'Full Name',
        'company_name' => 'Company / Factory Name',
        'phone' => 'Mobile / WhatsApp',
        'work_phone' => 'Work Phone',
        'email' => 'Email',
        'address' => 'Delivery / Company Address',
        'tin' => 'TIN',
        'customer_type' => 'Customer Type',
        'currency' => 'Currency',
        'outstanding_balance' => 'Outstanding Balance (NGN)',
        'credit_limit' => 'Credit Limit (NGN)',
        'payment_terms_days' => 'Payment Terms (Days)',
        'created_at' => 'Created At',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *   format?: string,
     *   segment?: string,
     *   limit?: int|null,
     *   sort?: string,
     *   columns?: list<string>,
     * }  $options
     */
    public function export(Business $business, User $actor, array $options, ?string $ip = null): StreamedResponse|BinaryFileResponse|JsonResponse
    {
        $format = ($options['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        $segment = (string) ($options['segment'] ?? 'all');
        $limit = isset($options['limit']) && (int) $options['limit'] > 0 ? min(5000, (int) $options['limit']) : null;
        $sort = (string) ($options['sort'] ?? 'newest');

        $threshold = max(1, (int) config('exports.sync_threshold', 1000));
        $matchingCount = $this->buildFilteredQuery($business, $segment)->count();
        $effectiveCount = $limit !== null ? min($matchingCount, $limit) : $matchingCount;

        if ($effectiveCount > $threshold) {
            $exportJob = ExportJob::create([
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'resource' => 'customers',
                'format' => $format,
                'status' => ExportJob::STATUS_QUEUED,
                'filters' => $options,
                'row_count' => $effectiveCount,
            ]);

            GenerateExportJob::dispatch($exportJob->id);

            $this->audit->log($business, $actor, "export.customers_{$format}_queued", $exportJob, [
                'format' => $format,
                'segment' => $segment,
                'limit' => $limit,
                'count' => $effectiveCount,
            ], $ip);

            return response()->json([
                'queued' => true,
                'message' => "Large export queued ({$effectiveCount} contacts). We'll notify you as soon as it's ready to download.",
                'export_job' => $exportJob,
            ], 202);
        }

        $payload = $this->buildPayload($business, $options);

        $this->audit->log($business, $actor, "export.customers_{$format}", null, [
            'format' => $format,
            'segment' => $segment,
            'limit' => $limit,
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
        $segment = (string) ($options['segment'] ?? 'all');
        $limit = isset($options['limit']) && (int) $options['limit'] > 0 ? min(5000, (int) $options['limit']) : null;
        $sort = (string) ($options['sort'] ?? 'newest');

        $requestedCols = $options['columns'] ?? array_keys(self::AVAILABLE_COLUMNS);
        $columns = array_values(array_intersect($requestedCols, array_keys(self::AVAILABLE_COLUMNS)));
        if ($columns === []) {
            $columns = ['name', 'company_name', 'phone', 'email', 'address', 'outstanding_balance'];
        }

        $headers = array_map(fn (string $col): string => self::AVAILABLE_COLUMNS[$col], $columns);
        $rows = $this->queryCustomers($business, $segment, $sort, $limit, $columns);

        $date = now()->format('Y-m-d');
        $filename = PlatformBrand::slug()."-customers-{$segment}-{$date}.{$format}";

        return [
            'headers' => $headers,
            'rows' => $rows,
            'filename' => $filename,
            'sheetName' => 'Customers',
        ];
    }

    private function buildFilteredQuery(Business $business, string $segment): Builder
    {
        $openStatuses = [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE];

        $query = Customer::query()->where('business_id', $business->id);

        match ($segment) {
            'active' => $query->where(function (Builder $q): void {
                $q->whereHas('invoices')->orWhereHas('payments');
            }),
            'owing' => $query->whereHas('invoices', function (Builder $q) use ($openStatuses): void {
                $q->where('document_type', Invoice::DOC_INVOICE)
                    ->whereIn('status', $openStatuses)
                    ->whereRaw('total_kobo > paid_kobo');
            }),
            'business' => $query->where('customer_type', 'business'),
            'individual' => $query->where('customer_type', 'individual'),
            'portal' => $query->where('portal_enabled', true),
            default => null,
        };

        return $query;
    }

    /**
     * @param  list<string>  $columns
     * @return list<list<string>>
     */
    private function queryCustomers(Business $business, string $segment, string $sort, ?int $limit, array $columns): array
    {
        $openStatuses = [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE];

        $query = $this->buildFilteredQuery($business, $segment)
            ->withSum(
                ['invoices as outstanding_balance_kobo' => fn (Builder $q) => $q
                    ->where('document_type', Invoice::DOC_INVOICE)
                    ->whereIn('status', $openStatuses)],
                DB::raw('CASE WHEN total_kobo > paid_kobo THEN total_kobo - paid_kobo ELSE 0 END')
            );

        match ($sort) {
            'name_asc' => $query->orderBy('name', 'asc'),
            'balance_desc' => $query->orderByDesc('outstanding_balance_kobo')->orderBy('name', 'asc'),
            default => $query->orderByDesc('id'),
        };

        $rows = [];
        $query->chunk(250, function ($chunk) use (&$rows, $limit, $columns): bool {
            foreach ($chunk as $customer) {
                $rows[] = $this->mapRow($customer, $columns);
                if ($limit !== null && count($rows) >= $limit) {
                    return false;
                }
            }

            return true;
        });

        return $rows;
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function mapRow(Customer $c, array $columns): array
    {
        $row = [];
        foreach ($columns as $col) {
            $row[] = match ($col) {
                'name' => SecurityHelpers::sanitizeCsvCell($c->name),
                'company_name' => SecurityHelpers::sanitizeCsvCell($c->company_name),
                'phone' => SecurityHelpers::sanitizeCsvCell($c->phone),
                'work_phone' => SecurityHelpers::sanitizeCsvCell($c->work_phone),
                'email' => SecurityHelpers::sanitizeCsvCell($c->email),
                'address' => SecurityHelpers::sanitizeCsvCell($c->address),
                'tin' => SecurityHelpers::sanitizeCsvCell($c->tin),
                'customer_type' => (string) ($c->customer_type ?: 'business'),
                'currency' => (string) ($c->currency ?: 'NGN'),
                'outstanding_balance' => number_format(((int) ($c->outstanding_balance_kobo ?? 0)) / 100, 2, '.', ''),
                'credit_limit' => number_format(((int) ($c->credit_limit_kobo ?? 0)) / 100, 2, '.', ''),
                'payment_terms_days' => (string) ($c->payment_terms_days ?? 14),
                'created_at' => (string) optional($c->created_at)->toDateTimeString(),
                default => '',
            };
        }

        return $row;
    }
}
