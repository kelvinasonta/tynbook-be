<?php

namespace Modules\Finance\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Crm\Models\Deal;
use Modules\Finance\Models\Expense;
use Modules\Finance\Models\IncomeEntry;
use Modules\Inventory\Models\InventoryItem;
use Modules\Crm\Models\Lead;
use Modules\Inventory\Models\PurchaseOrder;
use Modules\Crm\Models\SalesOrder;
use Modules\Operations\Models\Task;
use Modules\Workspace\Services\ModuleManager;
use Carbon\Carbon;

class BusinessIntelligenceService
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function dashboard(Business $business, ?string $rawFromDate = null, ?string $rawToDate = null): array
    {
        $fromDate = ! empty($rawFromDate)
            ? Carbon::parse($rawFromDate)->toDateString()
            : now()->subMonths(5)->startOfMonth()->toDateString();

        $toDate = ! empty($rawToDate)
            ? Carbon::parse($rawToDate)->toDateString()
            : now()->endOfMonth()->toDateString();

        $fromDateTime = Carbon::parse($fromDate)->startOfDay();
        $toDateTime = Carbon::parse($toDate)->endOfDay();

        // 1. Profit & Loss (integer kobo math via SQL aggregates)
        $billedExpr = 'CASE WHEN (net_payable_kobo + COALESCE(late_fee_kobo, 0) - COALESCE(early_discount_kobo, 0)) > 0 THEN (net_payable_kobo + COALESCE(late_fee_kobo, 0) - COALESCE(early_discount_kobo, 0)) ELSE 0 END';

        $invoicedBilledKobo = (int) Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereBetween('issue_date', [$fromDate, $toDate])
            ->selectRaw("COALESCE(SUM({$billedExpr}), 0) as total_billed_kobo")
            ->value('total_billed_kobo');

        $paymentsCollectedKobo = (int) Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where(function ($q) use ($fromDateTime, $toDateTime): void {
                $q->whereBetween('paid_at', [$fromDateTime, $toDateTime])
                    ->orWhere(function ($sub) use ($fromDateTime, $toDateTime): void {
                        $sub->whereNull('paid_at')
                            ->whereBetween('created_at', [$fromDateTime, $toDateTime]);
                    });
            })
            ->sum('amount_kobo');

        $extraIncomeKobo = (int) IncomeEntry::where('status', '!=', 'void')
            ->whereBetween('received_date', [$fromDate, $toDate])
            ->sum('amount_kobo');

        $cashCollectedKobo = $paymentsCollectedKobo + $extraIncomeKobo;

        $operatingExpensesKobo = (int) Expense::whereIn('status', [Expense::STATUS_APPROVED, Expense::STATUS_PAID])
            ->whereBetween('expense_date', [$fromDate, $toDate])
            ->sum('amount_kobo');

        $netCashProfitKobo = $cashCollectedKobo - $operatingExpensesKobo;
        $netAccrualProfitKobo = $invoicedBilledKobo - $operatingExpensesKobo;

        $grossMarginPercent = $invoicedBilledKobo > 0
            ? round(($netAccrualProfitKobo / $invoicedBilledKobo) * 100, 1)
            : ($cashCollectedKobo > 0 ? round(($netCashProfitKobo / $cashCollectedKobo) * 100, 1) : 0.0);

        $cashMarginPercent = $cashCollectedKobo > 0
            ? round(($netCashProfitKobo / $cashCollectedKobo) * 100, 1)
            : 0.0;

        // 2. AR vs AP Summary (SQL aggregate)
        $today = now()->startOfDay();
        $todayStr = $today->toDateString();
        $effectiveExpr = 'CASE WHEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) > 0 THEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) ELSE 0 END';
        $balExpr = "CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END";

        $arAgg = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balExpr}) > 0 THEN 1 ELSE 0 END), 0) as open_invoices_count")
            ->selectRaw("COALESCE(SUM({$balExpr}), 0) as open_receivables_kobo")
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? THEN ({$balExpr}) ELSE 0 END), 0) as overdue_receivables_kobo", [$todayStr])
            ->first();

        $openInvoicesCount = (int) ($arAgg->open_invoices_count ?? 0);
        $openReceivablesKobo = (int) ($arAgg->open_receivables_kobo ?? 0);
        $overdueReceivablesKobo = (int) ($arAgg->overdue_receivables_kobo ?? 0);

        $pendingExpensePayablesKobo = (int) Expense::whereIn('status', [
            Expense::STATUS_PENDING,
            Expense::STATUS_APPROVED,
        ])->sum('amount_kobo');

        $inventoryEnabled = $this->modules->isEnabled($business, 'inventory');
        $openPurchaseOrdersKobo = 0;
        if ($inventoryEnabled) {
            $openPurchaseOrdersKobo = (int) PurchaseOrder::whereNotIn('status', [
                'received',
                'cancelled',
                'closed',
            ])->sum('total_kobo');
        }

        $pendingPayablesKobo = $pendingExpensePayablesKobo + $openPurchaseOrdersKobo;

        // 3. Monthly Trend (6 months ending at to_date, or full period months)
        $trendEndMonth = Carbon::parse($toDate)->startOfMonth();
        $trendStartMonth = Carbon::parse($fromDate)->startOfMonth();
        if ($trendStartMonth->diffInMonths($trendEndMonth) > 11) {
            $trendStartMonth = (clone $trendEndMonth)->subMonths(5);
        }

        $monthlyMap = [];
        $cursor = (clone $trendStartMonth);
        while ($cursor->lte($trendEndMonth)) {
            $key = $cursor->format('Y-m');
            $monthlyMap[$key] = [
                'month' => $key,
                'label' => $cursor->format('M Y'),
                'revenue_collected_kobo' => 0,
                'invoiced_billed_kobo' => 0,
                'expenses_kobo' => 0,
                'net_cashflow_kobo' => 0,
            ];
            $cursor->addMonth();
        }

        $invMonthExpr = $this->monthKeyExpr(Invoice::query()->getConnection()->getDriverName(), 'issue_date');
        $invoiceMonthly = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereNotNull('issue_date')
            ->whereBetween('issue_date', [$fromDate, $toDate])
            ->selectRaw("{$invMonthExpr} as month_key")
            ->selectRaw("COALESCE(SUM({$billedExpr}), 0) as total_kobo")
            ->groupByRaw($invMonthExpr)
            ->get();

        foreach ($invoiceMonthly as $row) {
            $key = (string) $row->month_key;
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['invoiced_billed_kobo'] += (int) $row->total_kobo;
            }
        }

        $payDriver = Payment::query()->getConnection()->getDriverName();
        $payMonthExpr = $this->monthKeyExpr($payDriver, 'COALESCE(paid_at, created_at)');
        $paymentMonthly = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where(function ($q) use ($fromDateTime, $toDateTime): void {
                $q->whereBetween('paid_at', [$fromDateTime, $toDateTime])
                    ->orWhere(function ($sub) use ($fromDateTime, $toDateTime): void {
                        $sub->whereNull('paid_at')
                            ->whereBetween('created_at', [$fromDateTime, $toDateTime]);
                    });
            })
            ->selectRaw("{$payMonthExpr} as month_key")
            ->selectRaw('COALESCE(SUM(amount_kobo), 0) as total_kobo')
            ->groupByRaw($payMonthExpr)
            ->get();

        foreach ($paymentMonthly as $row) {
            $key = (string) $row->month_key;
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['revenue_collected_kobo'] += (int) $row->total_kobo;
            }
        }

        $incMonthExpr = $this->monthKeyExpr(IncomeEntry::query()->getConnection()->getDriverName(), 'received_date');
        $incomeMonthly = IncomeEntry::where('status', '!=', 'void')
            ->whereNotNull('received_date')
            ->whereBetween('received_date', [$fromDate, $toDate])
            ->selectRaw("{$incMonthExpr} as month_key")
            ->selectRaw('COALESCE(SUM(amount_kobo), 0) as total_kobo')
            ->groupByRaw($incMonthExpr)
            ->get();

        foreach ($incomeMonthly as $row) {
            $key = (string) $row->month_key;
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['revenue_collected_kobo'] += (int) $row->total_kobo;
            }
        }

        $expMonthExpr = $this->monthKeyExpr(Expense::query()->getConnection()->getDriverName(), 'expense_date');
        $expenseMonthly = Expense::whereIn('status', [Expense::STATUS_APPROVED, Expense::STATUS_PAID])
            ->whereNotNull('expense_date')
            ->whereBetween('expense_date', [$fromDate, $toDate])
            ->selectRaw("{$expMonthExpr} as month_key")
            ->selectRaw('COALESCE(SUM(amount_kobo), 0) as total_kobo')
            ->groupByRaw($expMonthExpr)
            ->get();

        foreach ($expenseMonthly as $row) {
            $key = (string) $row->month_key;
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['expenses_kobo'] += (int) $row->total_kobo;
            }
        }

        foreach ($monthlyMap as $key => $row) {
            $monthlyMap[$key]['net_cashflow_kobo'] = $row['revenue_collected_kobo'] - $row['expenses_kobo'];
        }

        // 4. Top 5 Customer Performance by collected & billed value (SQL groupBy)
        $customerStats = [];

        $invByCustomer = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereBetween('issue_date', [$fromDate, $toDate])
            ->whereNotNull('customer_id')
            ->where('customer_id', '>', 0)
            ->groupBy('customer_id')
            ->selectRaw('customer_id')
            ->selectRaw("COALESCE(SUM({$billedExpr}), 0) as billed_kobo")
            ->selectRaw('COUNT(*) as invoices_count')
            ->get();

        foreach ($invByCustomer as $row) {
            $cid = (int) $row->customer_id;
            $customerStats[$cid] = [
                'customer_id' => $cid,
                'billed_kobo' => (int) $row->billed_kobo,
                'collected_kobo' => 0,
                'invoices_count' => (int) $row->invoices_count,
            ];
        }

        $payByCustomer = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->whereNotNull('customer_id')
            ->where('customer_id', '>', 0)
            ->where(function ($q) use ($fromDateTime, $toDateTime): void {
                $q->whereBetween('paid_at', [$fromDateTime, $toDateTime])
                    ->orWhere(function ($sub) use ($fromDateTime, $toDateTime): void {
                        $sub->whereNull('paid_at')
                            ->whereBetween('created_at', [$fromDateTime, $toDateTime]);
                    });
            })
            ->groupBy('customer_id')
            ->selectRaw('customer_id, COALESCE(SUM(amount_kobo), 0) as collected_kobo')
            ->get();

        foreach ($payByCustomer as $row) {
            $cid = (int) $row->customer_id;
            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = [
                    'customer_id' => $cid,
                    'billed_kobo' => 0,
                    'collected_kobo' => 0,
                    'invoices_count' => 0,
                ];
            }
            $customerStats[$cid]['collected_kobo'] += (int) $row->collected_kobo;
        }

        $incByCustomer = IncomeEntry::where('status', '!=', 'void')
            ->whereBetween('received_date', [$fromDate, $toDate])
            ->whereNotNull('customer_id')
            ->where('customer_id', '>', 0)
            ->groupBy('customer_id')
            ->selectRaw('customer_id, COALESCE(SUM(amount_kobo), 0) as collected_kobo')
            ->get();

        foreach ($incByCustomer as $row) {
            $cid = (int) $row->customer_id;
            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = [
                    'customer_id' => $cid,
                    'billed_kobo' => 0,
                    'collected_kobo' => 0,
                    'invoices_count' => 0,
                ];
            }
            $customerStats[$cid]['collected_kobo'] += (int) $row->collected_kobo;
        }

        $statsList = array_values($customerStats);
        usort($statsList, static function (array $a, array $b): int {
            $byCollected = $b['collected_kobo'] <=> $a['collected_kobo'];

            return $byCollected !== 0 ? $byCollected : ($b['billed_kobo'] <=> $a['billed_kobo']);
        });
        $topStats = array_slice($statsList, 0, 5);

        $topCustomerIds = array_column($topStats, 'customer_id');
        $customersMap = $topCustomerIds === []
            ? collect()
            : Customer::where('business_id', $business->id)
                ->whereIn('id', $topCustomerIds)
                ->get(['id', 'name', 'company_name'])
                ->keyBy('id');

        $topCustomers = array_map(static function (array $row) use ($customersMap): array {
            $cust = $customersMap->get($row['customer_id']);

            return [
                'customer_id' => $row['customer_id'],
                'name' => $cust?->name ?? 'Customer #'.$row['customer_id'],
                'company_name' => $cust?->company_name,
                'collected_kobo' => $row['collected_kobo'],
                'billed_kobo' => $row['billed_kobo'],
                'outstanding_kobo' => max(0, $row['billed_kobo'] - $row['collected_kobo']),
                'invoices_count' => $row['invoices_count'],
            ];
        }, $topStats);

        // 5. Sales Order & CRM Pipeline Snapshot
        $crmEnabled = $this->modules->isEnabled($business, 'crm');
        $salesOrdersEnabled = $this->modules->isEnabled($business, 'sales_orders');

        $activeLeadsCount = 0;
        $openDealsCount = 0;
        $weightedDealValueKobo = 0;
        $totalDealPipelineKobo = 0;

        if ($crmEnabled) {
            $activeLeadsCount = (int) Lead::whereNotIn('stage', ['converted', 'lost', 'disqualified'])->count();

            $probExpr = 'CASE WHEN probability < 0 THEN 0 WHEN probability > 100 THEN 100 ELSE probability END';
            $dealAgg = Deal::whereNotIn('stage', ['won', 'lost', 'closed_won', 'closed_lost'])
                ->selectRaw('COUNT(*) as deals_count')
                ->selectRaw('COALESCE(SUM(value_kobo), 0) as total_pipeline_kobo')
                ->selectRaw("COALESCE(SUM(ROUND((value_kobo * {$probExpr}) / 100.0)), 0) as weighted_pipeline_kobo")
                ->first();

            $openDealsCount = (int) ($dealAgg->deals_count ?? 0);
            $totalDealPipelineKobo = (int) ($dealAgg->total_pipeline_kobo ?? 0);
            $weightedDealValueKobo = (int) ($dealAgg->weighted_pipeline_kobo ?? 0);
        }

        $fulfilledOrdersCount = 0;
        $fulfilledOrdersTotalKobo = 0;
        if ($salesOrdersEnabled) {
            $fulfilledQuery = SalesOrder::whereIn('status', ['fulfilled', 'delivered', 'completed']);
            $fulfilledOrdersCount = (int) (clone $fulfilledQuery)->count();
            $fulfilledOrdersTotalKobo = (int) (clone $fulfilledQuery)->sum('total_kobo');
        }

        // 6. Inventory & Workforce Snapshot
        $inventoryValuationKobo = 0;
        $lowStockCount = 0;

        if ($inventoryEnabled) {
            $invAgg = InventoryItem::where('is_active', true)
                ->selectRaw('COALESCE(SUM(ROUND(quantity_on_hand * unit_cost_kobo)), 0) as valuation_kobo')
                ->selectRaw('COALESCE(SUM(CASE WHEN quantity_on_hand <= reorder_level THEN 1 ELSE 0 END), 0) as low_stock_count')
                ->first();

            $inventoryValuationKobo = (int) ($invAgg->valuation_kobo ?? 0);
            $lowStockCount = (int) ($invAgg->low_stock_count ?? 0);
        }

        $openTasksCount = (int) Task::whereNotIn('status', ['done', 'completed', 'cancelled'])->count();
        $completedTasksCount = (int) Task::whereIn('status', ['done', 'completed'])->count();

        return [
            'period' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
            ],
            'profit_and_loss' => [
                'invoiced_billed_kobo' => $invoicedBilledKobo,
                'payments_collected_kobo' => $paymentsCollectedKobo,
                'extra_income_kobo' => $extraIncomeKobo,
                'cash_collected_kobo' => $cashCollectedKobo,
                'operating_expenses_kobo' => $operatingExpensesKobo,
                'net_cash_profit_kobo' => $netCashProfitKobo,
                'net_accrual_profit_kobo' => $netAccrualProfitKobo,
                'gross_margin_percent' => $grossMarginPercent,
                'cash_margin_percent' => $cashMarginPercent,
            ],
            'ar_vs_ap' => [
                'open_receivables_kobo' => $openReceivablesKobo,
                'open_invoices_count' => $openInvoicesCount,
                'overdue_receivables_kobo' => $overdueReceivablesKobo,
                'pending_expense_payables_kobo' => $pendingExpensePayablesKobo,
                'open_purchase_orders_kobo' => $openPurchaseOrdersKobo,
                'pending_payables_kobo' => $pendingPayablesKobo,
                'net_working_position_kobo' => $openReceivablesKobo - $pendingPayablesKobo,
            ],
            'monthly_trend' => array_values($monthlyMap),
            'top_customers' => $topCustomers,
            'pipeline_snapshot' => [
                'crm_enabled' => $crmEnabled,
                'sales_orders_enabled' => $salesOrdersEnabled,
                'active_leads_count' => $activeLeadsCount,
                'open_deals_count' => $openDealsCount,
                'weighted_deal_value_kobo' => $weightedDealValueKobo,
                'total_deal_pipeline_kobo' => $totalDealPipelineKobo,
                'fulfilled_orders_count' => $fulfilledOrdersCount,
                'fulfilled_orders_total_kobo' => $fulfilledOrdersTotalKobo,
            ],
            'operations_snapshot' => [
                'inventory_enabled' => $inventoryEnabled,
                'inventory_valuation_kobo' => $inventoryValuationKobo,
                'low_stock_count' => $lowStockCount,
                'open_tasks_count' => $openTasksCount,
                'completed_tasks_count' => $completedTasksCount,
            ],
        ];
    }

    private function monthKeyExpr(string $driver, string $columnExpr): string
    {
        return match ($driver) {
            'pgsql' => "to_char({$columnExpr}, 'YYYY-MM')",
            'mysql', 'mariadb' => "DATE_FORMAT({$columnExpr}, '%Y-%m')",
            default => "substr(CAST({$columnExpr} AS TEXT), 1, 7)",
        };
    }
}
