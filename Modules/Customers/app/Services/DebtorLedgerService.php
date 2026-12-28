<?php

namespace Modules\Customers\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Data\DebtorLedgerFilterData;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Customers\Services\CreditLimitService;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DebtorLedgerService
{
    public function __construct(
        private readonly CreditLimitService $creditLimits,
    ) {}

    /**
     * @return array{
     *   summary: array<string, mixed>,
     *   paginator: LengthAwarePaginator
     * }
     */
    public function paginateDebtors(
        Business $business,
        DebtorLedgerFilterData|string $filter,
        string $bucket = 'all',
        string $sort = 'overdue_desc',
        int $perPage = 15,
        int $currentPage = 1,
    ): array {
        $resolved = $filter instanceof DebtorLedgerFilterData
            ? $filter
            : new DebtorLedgerFilterData($filter, $bucket, $sort, $perPage, $currentPage);

        $search = trim($resolved->search);
        $bucket = $resolved->bucket;
        $sort = $resolved->sort;
        $perPage = max(1, min(100, $resolved->perPage));
        $currentPage = max(1, $resolved->page);

        $today = now()->startOfDay();
        $todayStr = $today->toDateString();
        $d30Str = $today->copy()->subDays(30)->toDateString();
        $d60Str = $today->copy()->subDays(60)->toDateString();

        $effectiveExpr = 'CASE WHEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) > 0 THEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) ELSE 0 END';
        $balExpr = "CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END";

        $aggSubquery = DB::table('invoices')
            ->where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->groupBy('customer_id')
            ->selectRaw('customer_id')
            ->selectRaw("COALESCE(SUM({$balExpr}), 0) as outstanding_kobo")
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NULL OR DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as current_kobo", [$todayStr])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as days_1_30_kobo", [$todayStr, $d30Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as days_31_60_kobo", [$d30Str, $d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? THEN ({$balExpr}) ELSE 0 END), 0) as days_60_plus_kobo", [$d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balExpr}) > 0 THEN 1 ELSE 0 END), 0) as open_invoices_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balExpr}) > 0 AND due_date IS NOT NULL AND DATE(due_date) < ? THEN 1 ELSE 0 END), 0) as overdue_invoices_count", [$todayStr])
            ->selectRaw("MIN(CASE WHEN ({$balExpr}) > 0 AND due_date IS NOT NULL THEN DATE(due_date) ELSE NULL END) as oldest_due_date")
            ->havingRaw('outstanding_kobo > 0');

        $summaryRow = DB::query()
            ->fromSub($aggSubquery, 'agg')
            ->join('customers', 'customers.id', '=', 'agg.customer_id')
            ->where('customers.business_id', $business->id)
            ->selectRaw('COALESCE(SUM(agg.outstanding_kobo), 0) as total_receivables_kobo')
            ->selectRaw('COALESCE(SUM(agg.days_1_30_kobo + agg.days_31_60_kobo + agg.days_60_plus_kobo), 0) as overdue_receivables_kobo')
            ->selectRaw('COALESCE(SUM(agg.current_kobo), 0) as current_kobo')
            ->selectRaw('COALESCE(SUM(agg.days_1_30_kobo), 0) as days_1_30_kobo')
            ->selectRaw('COALESCE(SUM(agg.days_31_60_kobo), 0) as days_31_60_kobo')
            ->selectRaw('COALESCE(SUM(agg.days_60_plus_kobo), 0) as days_60_plus_kobo')
            ->selectRaw('COUNT(*) as debtors_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN (agg.days_1_30_kobo + agg.days_31_60_kobo + agg.days_60_plus_kobo) > 0 THEN 1 ELSE 0 END), 0) as overdue_debtors_count')
            ->first();

        $summary = [
            'total_receivables_kobo' => (int) ($summaryRow->total_receivables_kobo ?? 0),
            'overdue_receivables_kobo' => (int) ($summaryRow->overdue_receivables_kobo ?? 0),
            'current_receivables_kobo' => (int) ($summaryRow->current_kobo ?? 0),
            'debtors_count' => (int) ($summaryRow->debtors_count ?? 0),
            'overdue_debtors_count' => (int) ($summaryRow->overdue_debtors_count ?? 0),
            'aging' => [
                'current_kobo' => (int) ($summaryRow->current_kobo ?? 0),
                'days_1_30_kobo' => (int) ($summaryRow->days_1_30_kobo ?? 0),
                'days_31_60_kobo' => (int) ($summaryRow->days_31_60_kobo ?? 0),
                'days_60_plus_kobo' => (int) ($summaryRow->days_60_plus_kobo ?? 0),
            ],
        ];

        $overdueExpr = '(agg.days_1_30_kobo + agg.days_31_60_kobo + agg.days_60_plus_kobo)';

        $query = DB::query()
            ->fromSub($aggSubquery, 'agg')
            ->join('customers', 'customers.id', '=', 'agg.customer_id')
            ->where('customers.business_id', $business->id)
            ->select([
                'customers.id as customer_id',
                'customers.uuid as customer_uuid',
                'customers.name',
                'customers.company_name',
                'customers.phone',
                'customers.email',
                'customers.tin',
                'customers.payment_terms_days',
                'customers.credit_limit_kobo',
                'customers.credit_limit_mode',
                'agg.outstanding_kobo',
                'agg.current_kobo',
                'agg.days_1_30_kobo',
                'agg.days_31_60_kobo',
                'agg.days_60_plus_kobo',
                'agg.open_invoices_count',
                'agg.overdue_invoices_count',
                'agg.oldest_due_date',
            ])
            ->selectRaw("{$overdueExpr} as overdue_kobo");

        if ($search !== '') {
            $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
            $query->where(function ($sub) use ($pattern): void {
                $sub->whereRaw("LOWER(customers.name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(customers.company_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(customers.phone) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(customers.email, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(customers.tin, '')) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if ($bucket === 'overdue') {
            $query->whereRaw("{$overdueExpr} > 0");
        } elseif ($bucket === 'current') {
            $query->where('agg.current_kobo', '>', 0);
        } elseif (in_array($bucket, ['days_1_30', 'days_31_60', 'days_60_plus'], true)) {
            $query->where("agg.{$bucket}_kobo", '>', 0);
        }

        match ($sort) {
            'balance_desc' => $query
                ->orderByDesc('agg.outstanding_kobo')
                ->orderByDesc('overdue_kobo'),
            'oldest_desc' => $query
                ->orderByRaw('CASE WHEN agg.oldest_due_date IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('agg.oldest_due_date', 'asc')
                ->orderByDesc('overdue_kobo')
                ->orderByDesc('agg.outstanding_kobo'),
            'name_asc' => $query
                ->orderByRaw("LOWER(COALESCE(NULLIF(customers.company_name, ''), customers.name)) ASC"),
            default => $query
                ->orderByDesc('overdue_kobo')
                ->orderByRaw('CASE WHEN agg.oldest_due_date IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('agg.oldest_due_date', 'asc')
                ->orderByDesc('agg.outstanding_kobo'),
        };

        $sqlPaginator = $query->paginate($perPage, ['*'], 'page', $currentPage);
        $pageItems = collect($sqlPaginator->items());
        $latestPayments = $pageItems->isEmpty()
            ? collect()
            : $this->fetchLatestPaymentsForCustomers(
                $business,
                $pageItems->pluck('customer_id')->map(static fn ($id): int => (int) $id)->all()
            );

        $hydrated = $pageItems->map(function (object $row) use ($business, $today, $latestPayments): array {
            $cid = (int) $row->customer_id;
            $outstanding = (int) $row->outstanding_kobo;
            $limit = (int) $row->credit_limit_kobo;
            $oldestDueDate = $row->oldest_due_date !== null ? (string) $row->oldest_due_date : null;
            $maxDaysOverdue = 0;
            if ($oldestDueDate !== null) {
                $oldest = Carbon::parse($oldestDueDate)->startOfDay();
                if ($oldest->lt($today)) {
                    $maxDaysOverdue = (int) $oldest->diffInDays($today);
                }
            }

            $custModel = new Customer([
                'credit_limit_mode' => $row->credit_limit_mode,
            ]);
            $lastPay = $latestPayments->get($cid);

            return [
                'customer_id' => $cid,
                'customer_uuid' => $row->customer_uuid,
                'name' => $row->name,
                'company_name' => $row->company_name,
                'phone' => $row->phone,
                'email' => $row->email,
                'tin' => $row->tin,
                'payment_terms_days' => (int) $row->payment_terms_days,
                'credit_limit_kobo' => $limit,
                'effective_credit_limit_mode' => $this->creditLimits->effectiveMode($business, $custModel),
                'outstanding_kobo' => $outstanding,
                'overdue_kobo' => (int) $row->overdue_kobo,
                'current_kobo' => (int) $row->current_kobo,
                'days_1_30_kobo' => (int) $row->days_1_30_kobo,
                'days_31_60_kobo' => (int) $row->days_31_60_kobo,
                'days_60_plus_kobo' => (int) $row->days_60_plus_kobo,
                'open_invoices_count' => (int) $row->open_invoices_count,
                'overdue_invoices_count' => (int) $row->overdue_invoices_count,
                'max_days_overdue' => $maxDaysOverdue,
                'oldest_due_date' => $oldestDueDate,
                'last_payment_at' => $lastPay?->paid_at ? Carbon::parse($lastPay->paid_at)->toDateString() : null,
                'last_payment_amount_kobo' => $lastPay ? (int) $lastPay->amount_kobo : null,
                'credit_utilization_percent' => $limit > 0
                    ? (int) min(999, round(($outstanding / $limit) * 100))
                    : null,
            ];
        })->values();

        $paginator = new LengthAwarePaginator(
            $hydrated,
            $sqlPaginator->total(),
            $perPage,
            $currentPage
        );

        return [
            'summary' => $summary,
            'paginator' => $paginator,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function customerStatement(Business $business, Customer $customer): array
    {
        $today = now()->startOfDay();

        $invoices = Invoice::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get([
                'id',
                'uuid',
                'business_id',
                'customer_id',
                'document_type',
                'invoice_number',
                'public_token',
                'issue_date',
                'due_date',
                'net_payable_kobo',
                'early_discount_enabled',
                'early_discount_rate',
                'early_discount_deadline',
                'early_discount_kobo',
                'late_fee_kobo',
                'paid_kobo',
                'wht_kobo',
                'status',
                'created_at',
            ]);

        $confirmedPayments = Payment::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->with('invoice:id,uuid,invoice_number')
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get([
                'id',
                'invoice_id',
                'customer_id',
                'amount_kobo',
                'method',
                'status',
                'reference',
                'paid_at',
                'created_at',
            ]);

        $aging = [
            'current_kobo' => 0,
            'days_1_30_kobo' => 0,
            'days_31_60_kobo' => 0,
            'days_60_plus_kobo' => 0,
        ];
        $openInvoices = [];
        $overdueKobo = 0;
        $overdueInvoicesCount = 0;
        $maxDaysOverdue = 0;

        foreach ($invoices as $inv) {
            if (! in_array($inv->status, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE], true)) {
                continue;
            }
            $balance = (int) $inv->balance_kobo;
            if ($balance <= 0) {
                continue;
            }

            $daysOver = $inv->due_date && $inv->due_date->lt($today)
                ? (int) $inv->due_date->diffInDays($today)
                : 0;

            if ($daysOver === 0) {
                $bucketKey = 'current';
                $aging['current_kobo'] += $balance;
            } elseif ($daysOver <= 30) {
                $bucketKey = 'days_1_30';
                $aging['days_1_30_kobo'] += $balance;
                $overdueKobo += $balance;
                $overdueInvoicesCount++;
            } elseif ($daysOver <= 60) {
                $bucketKey = 'days_31_60';
                $aging['days_31_60_kobo'] += $balance;
                $overdueKobo += $balance;
                $overdueInvoicesCount++;
            } else {
                $bucketKey = 'days_60_plus';
                $aging['days_60_plus_kobo'] += $balance;
                $overdueKobo += $balance;
                $overdueInvoicesCount++;
            }

            $maxDaysOverdue = max($maxDaysOverdue, $daysOver);

            $openInvoices[] = [
                'id' => $inv->id,
                'uuid' => $inv->uuid,
                'invoice_number' => $inv->invoice_number,
                'public_token' => $inv->public_token,
                'issue_date' => $inv->issue_date?->toDateString(),
                'due_date' => $inv->due_date?->toDateString(),
                'status' => $inv->status,
                'net_payable_kobo' => (int) $inv->net_payable_kobo,
                'early_discount_kobo' => (int) ($inv->early_discount_kobo ?? 0),
                'late_fee_kobo' => (int) ($inv->late_fee_kobo ?? 0),
                'effective_payable_kobo' => (int) $inv->effective_payable_kobo,
                'paid_kobo' => (int) $inv->paid_kobo,
                'balance_kobo' => $balance,
                'days_overdue' => $daysOver,
                'aging_bucket' => $bucketKey,
            ];
        }

        usort($openInvoices, fn (array $a, array $b): int => [$b['days_overdue'], $a['due_date']] <=> [$a['days_overdue'], $b['due_date']]);

        $events = [];
        foreach ($invoices as $inv) {
            $events[] = [
                'sort_date' => $inv->issue_date?->toDateString() ?? $inv->created_at?->toDateString() ?? now()->toDateString(),
                'sort_order' => 0,
                'sort_id' => $inv->id,
                'entry_id' => 'inv-'.$inv->id,
                'date' => $inv->issue_date?->toDateString() ?? $inv->created_at?->toDateString(),
                'type' => 'invoice',
                'reference' => $inv->invoice_number,
                'description' => $inv->wht_kobo > 0
                    ? 'Invoice issued (net of WHT)'
                    : 'Invoice issued',
                'debit_kobo' => (int) $inv->effective_payable_kobo,
                'credit_kobo' => 0,
                'invoice_id' => $inv->id,
                'invoice_uuid' => $inv->uuid,
                'status' => $inv->status,
            ];
        }

        foreach ($confirmedPayments as $pay) {
            $payDate = $pay->paid_at?->toDateString() ?? $pay->created_at?->toDateString() ?? now()->toDateString();
            $methodLabel = ucfirst(str_replace('_', ' ', (string) $pay->method));
            $invRef = $pay->invoice?->invoice_number;

            $events[] = [
                'sort_date' => $payDate,
                'sort_order' => 1,
                'sort_id' => $pay->id,
                'entry_id' => 'pay-'.$pay->id,
                'date' => $payDate,
                'type' => 'payment',
                'reference' => $pay->reference ?: 'PAY-'.$pay->id,
                'description' => $invRef ? "{$methodLabel} · {$invRef}" : $methodLabel,
                'debit_kobo' => 0,
                'credit_kobo' => (int) $pay->amount_kobo,
                'invoice_id' => $pay->invoice_id,
                'invoice_uuid' => $pay->invoice?->uuid,
                'status' => $pay->status,
            ];
        }

        usort($events, function (array $a, array $b): int {
            return [$a['sort_date'], $a['sort_order'], $a['sort_id']]
                <=> [$b['sort_date'], $b['sort_order'], $b['sort_id']];
        });

        $runningBalance = 0;
        $ledgerEntries = [];
        foreach ($events as $event) {
            $runningBalance += $event['debit_kobo'] - $event['credit_kobo'];
            $ledgerEntries[] = [
                'entry_id' => $event['entry_id'],
                'date' => $event['date'],
                'type' => $event['type'],
                'reference' => $event['reference'],
                'description' => $event['description'],
                'debit_kobo' => $event['debit_kobo'],
                'credit_kobo' => $event['credit_kobo'],
                'running_balance_kobo' => $runningBalance,
                'invoice_id' => $event['invoice_id'],
                'invoice_uuid' => $event['invoice_uuid'],
                'status' => $event['status'],
            ];
        }

        $totalBilledKobo = (int) $invoices->sum(static fn (Invoice $inv): int => (int) $inv->effective_payable_kobo);
        $totalPaidKobo = (int) $invoices->sum('paid_kobo');
        $outstandingKobo = max(0, $totalBilledKobo - $totalPaidKobo);

        return [
            'customer' => [
                'id' => $customer->id,
                'uuid' => $customer->uuid,
                'name' => $customer->name,
                'company_name' => $customer->company_name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'tin' => $customer->tin,
                'payment_terms_days' => (int) $customer->payment_terms_days,
                'credit_limit_kobo' => (int) $customer->credit_limit_kobo,
                'effective_credit_limit_mode' => $this->creditLimits->effectiveMode($business, $customer),
            ],
            'summary' => [
                'total_billed_kobo' => $totalBilledKobo,
                'total_paid_kobo' => $totalPaidKobo,
                'outstanding_kobo' => $outstandingKobo,
                'overdue_kobo' => $overdueKobo,
                'open_invoices_count' => count($openInvoices),
                'overdue_invoices_count' => $overdueInvoicesCount,
                'max_days_overdue' => $maxDaysOverdue,
                'aging' => $aging,
            ],
            'open_invoices' => $openInvoices,
            'ledger_entries' => $ledgerEntries,
        ];
    }

    public function streamCsvExport(Business $business, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $built = $this->buildDebtorRows($business);
        $rows = $built['rows']
            ->sort(function (array $a, array $b): int {
                return [$b['overdue_kobo'], $b['max_days_overdue'], $b['outstanding_kobo']]
                    <=> [$a['overdue_kobo'], $a['max_days_overdue'], $a['outstanding_kobo']];
            })
            ->values();

        $baseFilename = PlatformBrand::slug()."-debtor-ledger-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Debtor Aging', $format, function ($out) use ($rows): void {

            fputcsv($out, [
                'Customer Name',
                'Company',
                'TIN',
                'Phone',
                'Email',
                'Terms (Days)',
                'Total Outstanding (NGN)',
                'Overdue (NGN)',
                'Current (NGN)',
                '1-30 Days Late (NGN)',
                '31-60 Days Late (NGN)',
                '60+ Days Late (NGN)',
                'Open Invoices',
                'Max Days Overdue',
                'Last Payment Date',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    self::safeCsvCell($row['name']),
                    self::safeCsvCell($row['company_name'] ?? ''),
                    self::safeCsvCell($row['tin'] ?? ''),
                    self::safeCsvCell($row['phone']),
                    self::safeCsvCell($row['email'] ?? ''),
                    $row['payment_terms_days'],
                    Money::formatDecimal((int) $row['outstanding_kobo']),
                    Money::formatDecimal((int) $row['overdue_kobo']),
                    Money::formatDecimal((int) $row['current_kobo']),
                    Money::formatDecimal((int) $row['days_1_30_kobo']),
                    Money::formatDecimal((int) $row['days_31_60_kobo']),
                    Money::formatDecimal((int) $row['days_60_plus_kobo']),
                    $row['open_invoices_count'],
                    $row['max_days_overdue'],
                    self::safeCsvCell($row['last_payment_at'] ?? ''),
                ]);
            }
        });
    }

    /**
     * @return array{
     *   rows: Collection<int, array<string, mixed>>,
     *   summary: array<string, mixed>
     * }
     */
    private function buildDebtorRows(Business $business, string $search = '', bool $includePayments = true): array
    {
        $today = now()->startOfDay();
        $todayStr = $today->toDateString();
        $d30Str = $today->copy()->subDays(30)->toDateString();
        $d60Str = $today->copy()->subDays(60)->toDateString();

        $effectiveExpr = 'CASE WHEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) > 0 THEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) ELSE 0 END';
        $balExpr = "CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END";

        $aggregates = DB::table('invoices')
            ->where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->groupBy('customer_id')
            ->selectRaw('customer_id')
            ->selectRaw("COALESCE(SUM({$balExpr}), 0) as outstanding_kobo")
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NULL OR DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as current_kobo", [$todayStr])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as days_1_30_kobo", [$todayStr, $d30Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balExpr}) ELSE 0 END), 0) as days_31_60_kobo", [$d30Str, $d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? THEN ({$balExpr}) ELSE 0 END), 0) as days_60_plus_kobo", [$d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balExpr}) > 0 THEN 1 ELSE 0 END), 0) as open_invoices_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balExpr}) > 0 AND due_date IS NOT NULL AND DATE(due_date) < ? THEN 1 ELSE 0 END), 0) as overdue_invoices_count", [$todayStr])
            ->selectRaw("MIN(CASE WHEN ({$balExpr}) > 0 AND due_date IS NOT NULL THEN DATE(due_date) ELSE NULL END) as oldest_due_date")
            ->get()
            ->filter(static fn (object $r): bool => (int) $r->outstanding_kobo > 0)
            ->values();

        $globalAging = [
            'current_kobo' => 0,
            'days_1_30_kobo' => 0,
            'days_31_60_kobo' => 0,
            'days_60_plus_kobo' => 0,
        ];
        $totalReceivablesKobo = 0;
        $overdueReceivablesKobo = 0;
        $debtorsCount = 0;
        $overdueDebtorsCount = 0;

        if ($aggregates->isEmpty()) {
            return [
                'rows' => collect(),
                'summary' => [
                    'total_receivables_kobo' => 0,
                    'overdue_receivables_kobo' => 0,
                    'current_receivables_kobo' => 0,
                    'debtors_count' => 0,
                    'overdue_debtors_count' => 0,
                    'aging' => $globalAging,
                ],
            ];
        }

        $openCustomerIds = $aggregates->pluck('customer_id')->map(static fn ($id): int => (int) $id)->all();

        $allCustomers = collect();
        foreach (array_chunk($openCustomerIds, 500) as $idChunk) {
            Customer::where('business_id', $business->id)
                ->whereIn('id', $idChunk)
                ->get([
                    'id',
                    'uuid',
                    'business_id',
                    'name',
                    'company_name',
                    'phone',
                    'email',
                    'tin',
                    'payment_terms_days',
                    'credit_limit_kobo',
                    'credit_limit_mode',
                ])
                ->each(function (Customer $cust) use ($allCustomers): void {
                    $allCustomers->put((int) $cust->id, $cust);
                });
        }

        $matchedCustomerIds = null;
        if ($search !== '') {
            $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
            $matchedCustomerIds = [];
            foreach (array_chunk($openCustomerIds, 500) as $idChunk) {
                $ids = Customer::where('business_id', $business->id)
                    ->whereIn('id', $idChunk)
                    ->where(function ($sub) use ($pattern): void {
                        $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(tin, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    })
                    ->pluck('id')
                    ->all();
                foreach ($ids as $id) {
                    $matchedCustomerIds[(int) $id] = true;
                }
            }
        }

        $latestPaymentsByCustomer = $includePayments
            ? $this->fetchLatestPaymentsForCustomers($business, $openCustomerIds)
            : collect();

        $rows = [];
        foreach ($aggregates as $agg) {
            $cid = (int) $agg->customer_id;
            /** @var Customer|null $cust */
            $cust = $allCustomers->get($cid);
            if (! $cust) {
                continue;
            }

            $outstanding = (int) $agg->outstanding_kobo;
            $current = (int) $agg->current_kobo;
            $d1_30 = (int) $agg->days_1_30_kobo;
            $d31_60 = (int) $agg->days_31_60_kobo;
            $d60Plus = (int) $agg->days_60_plus_kobo;
            $overdue = $d1_30 + $d31_60 + $d60Plus;

            $totalReceivablesKobo += $outstanding;
            $overdueReceivablesKobo += $overdue;
            $globalAging['current_kobo'] += $current;
            $globalAging['days_1_30_kobo'] += $d1_30;
            $globalAging['days_31_60_kobo'] += $d31_60;
            $globalAging['days_60_plus_kobo'] += $d60Plus;
            $debtorsCount++;
            if ($overdue > 0) {
                $overdueDebtorsCount++;
            }

            if ($matchedCustomerIds !== null && ! isset($matchedCustomerIds[$cid])) {
                continue;
            }

            $oldestDueDate = $agg->oldest_due_date !== null ? (string) $agg->oldest_due_date : null;
            $maxDaysOverdue = 0;
            if ($oldestDueDate !== null) {
                $oldest = Carbon::parse($oldestDueDate)->startOfDay();
                if ($oldest->lt($today)) {
                    $maxDaysOverdue = (int) $oldest->diffInDays($today);
                }
            }

            $limit = (int) $cust->credit_limit_kobo;
            $lastPay = $latestPaymentsByCustomer->get($cid);

            $rows[] = [
                'customer_id' => $cid,
                'customer_uuid' => $cust->uuid,
                'name' => $cust->name,
                'company_name' => $cust->company_name,
                'phone' => $cust->phone,
                'email' => $cust->email,
                'tin' => $cust->tin,
                'payment_terms_days' => (int) $cust->payment_terms_days,
                'credit_limit_kobo' => $limit,
                'effective_credit_limit_mode' => $this->creditLimits->effectiveMode($business, $cust),
                'outstanding_kobo' => $outstanding,
                'overdue_kobo' => $overdue,
                'current_kobo' => $current,
                'days_1_30_kobo' => $d1_30,
                'days_31_60_kobo' => $d31_60,
                'days_60_plus_kobo' => $d60Plus,
                'open_invoices_count' => (int) $agg->open_invoices_count,
                'overdue_invoices_count' => (int) $agg->overdue_invoices_count,
                'max_days_overdue' => $maxDaysOverdue,
                'oldest_due_date' => $oldestDueDate,
                'last_payment_at' => $lastPay?->paid_at ? Carbon::parse($lastPay->paid_at)->toDateString() : null,
                'last_payment_amount_kobo' => $lastPay ? (int) $lastPay->amount_kobo : null,
                'credit_utilization_percent' => $limit > 0
                    ? (int) min(999, round(($outstanding / $limit) * 100))
                    : null,
            ];
        }

        return [
            'rows' => collect($rows),
            'summary' => [
                'total_receivables_kobo' => $totalReceivablesKobo,
                'overdue_receivables_kobo' => $overdueReceivablesKobo,
                'current_receivables_kobo' => $globalAging['current_kobo'],
                'debtors_count' => $debtorsCount,
                'overdue_debtors_count' => $overdueDebtorsCount,
                'aging' => $globalAging,
            ],
        ];
    }

    /**
     * @param  list<int>  $customerIds
     * @return Collection<int, object>
     */
    private function fetchLatestPaymentsForCustomers(Business $business, array $customerIds): Collection
    {
        if ($customerIds === []) {
            return collect();
        }

        $result = collect();
        foreach (array_chunk($customerIds, 500) as $idChunk) {
            DB::table('payments')
                ->where('business_id', $business->id)
                ->where('status', Payment::STATUS_CONFIRMED)
                ->whereIn('customer_id', $idChunk)
                ->orderByDesc('paid_at')
                ->orderByDesc('id')
                ->get(['customer_id', 'amount_kobo', 'paid_at'])
                ->unique('customer_id')
                ->each(function (object $payment) use ($result): void {
                    $result->put((int) $payment->customer_id, $payment);
                });
        }

        return $result;
    }

    private static function safeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && $str[0] === "\n") {
            return "'".$str;
        }

        return SecurityHelpers::sanitizeCsvCell($str);
    }
}
