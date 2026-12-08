<?php

namespace Modules\Finance\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\IncomeEntry;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\SalesOrder;
use Modules\Shared\Models\Tenant\Task;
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

        // 1. Profit & Loss (integer kobo math)
        $periodInvoices = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereBetween('issue_date', [$fromDate, $toDate])
            ->get(['id', 'customer_id', 'issue_date', 'net_payable_kobo', 'late_fee_kobo', 'early_discount_kobo']);

        $invoicedBilledKobo = 0;
        foreach ($periodInvoices as $inv) {
            $invoicedBilledKobo += max(
                0,
                (int) $inv->net_payable_kobo + (int) $inv->late_fee_kobo - (int) $inv->early_discount_kobo
            );
        }

        $periodPayments = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where(function ($q) use ($fromDateTime, $toDateTime): void {
                $q->whereBetween('paid_at', [$fromDateTime, $toDateTime])
                    ->orWhere(function ($sub) use ($fromDateTime, $toDateTime): void {
                        $sub->whereNull('paid_at')
                            ->whereBetween('created_at', [$fromDateTime, $toDateTime]);
                    });
            })
            ->get(['id', 'customer_id', 'amount_kobo', 'paid_at', 'created_at']);

        $paymentsCollectedKobo = 0;
        foreach ($periodPayments as $payment) {
            $paymentsCollectedKobo += (int) $payment->amount_kobo;
        }

        $periodIncomeEntries = IncomeEntry::where('status', '!=', 'void')
            ->whereBetween('received_date', [$fromDate, $toDate])
            ->get(['id', 'customer_id', 'amount_kobo', 'received_date']);

        $extraIncomeKobo = 0;
        foreach ($periodIncomeEntries as $income) {
            $extraIncomeKobo += (int) $income->amount_kobo;
        }

        $cashCollectedKobo = $paymentsCollectedKobo + $extraIncomeKobo;

        $periodExpenses = Expense::whereIn('status', [Expense::STATUS_APPROVED, Expense::STATUS_PAID])
            ->whereBetween('expense_date', [$fromDate, $toDate])
            ->get(['id', 'amount_kobo', 'expense_date']);

        $operatingExpensesKobo = 0;
        foreach ($periodExpenses as $exp) {
            $operatingExpensesKobo += (int) $exp->amount_kobo;
        }

        $netCashProfitKobo = $cashCollectedKobo - $operatingExpensesKobo;
        $netAccrualProfitKobo = $invoicedBilledKobo - $operatingExpensesKobo;

        $grossMarginPercent = $invoicedBilledKobo > 0
            ? round(($netAccrualProfitKobo / $invoicedBilledKobo) * 100, 1)
            : ($cashCollectedKobo > 0 ? round(($netCashProfitKobo / $cashCollectedKobo) * 100, 1) : 0.0);

        $cashMarginPercent = $cashCollectedKobo > 0
            ? round(($netCashProfitKobo / $cashCollectedKobo) * 100, 1)
            : 0.0;

        // 2. AR vs AP Summary
        $today = now()->startOfDay();
        $openInvoices = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->get();

        $openReceivablesKobo = 0;
        $overdueReceivablesKobo = 0;
        $openInvoicesCount = 0;

        foreach ($openInvoices as $openInv) {
            $balance = (int) $openInv->balance_kobo;
            if ($balance <= 0) {
                continue;
            }
            $openInvoicesCount++;
            $openReceivablesKobo += $balance;
            if ($openInv->due_date && $openInv->due_date->lt($today)) {
                $overdueReceivablesKobo += $balance;
            }
        }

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

        foreach ($periodInvoices as $inv) {
            if (! $inv->issue_date) {
                continue;
            }
            $key = $inv->issue_date->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['invoiced_billed_kobo'] += max(
                    0,
                    (int) $inv->net_payable_kobo + (int) $inv->late_fee_kobo - (int) $inv->early_discount_kobo
                );
            }
        }

        foreach ($periodPayments as $payment) {
            $dt = $payment->paid_at ?? $payment->created_at;
            if (! $dt) {
                continue;
            }
            $key = $dt->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['revenue_collected_kobo'] += (int) $payment->amount_kobo;
            }
        }

        foreach ($periodIncomeEntries as $income) {
            if (! $income->received_date) {
                continue;
            }
            $key = $income->received_date->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['revenue_collected_kobo'] += (int) $income->amount_kobo;
            }
        }

        foreach ($periodExpenses as $exp) {
            if (! $exp->expense_date) {
                continue;
            }
            $key = $exp->expense_date->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['expenses_kobo'] += (int) $exp->amount_kobo;
            }
        }

        foreach ($monthlyMap as $key => $row) {
            $monthlyMap[$key]['net_cashflow_kobo'] = $row['revenue_collected_kobo'] - $row['expenses_kobo'];
        }

        // 4. Top 5 Customer Performance by collected & billed value
        $customerStats = [];

        foreach ($periodInvoices as $inv) {
            $cid = (int) $inv->customer_id;
            if ($cid <= 0) {
                continue;
            }
            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = [
                    'customer_id' => $cid,
                    'billed_kobo' => 0,
                    'collected_kobo' => 0,
                    'invoices_count' => 0,
                ];
            }
            $customerStats[$cid]['billed_kobo'] += max(
                0,
                (int) $inv->net_payable_kobo + (int) $inv->late_fee_kobo - (int) $inv->early_discount_kobo
            );
            $customerStats[$cid]['invoices_count']++;
        }

        foreach ($periodPayments as $payment) {
            $cid = (int) $payment->customer_id;
            if ($cid <= 0) {
                continue;
            }
            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = [
                    'customer_id' => $cid,
                    'billed_kobo' => 0,
                    'collected_kobo' => 0,
                    'invoices_count' => 0,
                ];
            }
            $customerStats[$cid]['collected_kobo'] += (int) $payment->amount_kobo;
        }

        foreach ($periodIncomeEntries as $income) {
            $cid = (int) $income->customer_id;
            if ($cid <= 0) {
                continue;
            }
            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = [
                    'customer_id' => $cid,
                    'billed_kobo' => 0,
                    'collected_kobo' => 0,
                    'invoices_count' => 0,
                ];
            }
            $customerStats[$cid]['collected_kobo'] += (int) $income->amount_kobo;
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

            $openDeals = Deal::whereNotIn('stage', ['won', 'lost', 'closed_won', 'closed_lost'])
                ->get(['id', 'value_kobo', 'probability']);

            $openDealsCount = $openDeals->count();
            foreach ($openDeals as $deal) {
                $val = (int) $deal->value_kobo;
                $prob = max(0, min(100, (int) $deal->probability));
                $totalDealPipelineKobo += $val;
                $weightedDealValueKobo += (int) round(($val * $prob) / 100);
            }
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
            $activeItems = InventoryItem::where('is_active', true)
                ->get(['id', 'quantity_on_hand', 'reorder_level', 'unit_cost_kobo']);

            foreach ($activeItems as $item) {
                $qty = (float) $item->quantity_on_hand;
                $inventoryValuationKobo += (int) round($qty * (int) $item->unit_cost_kobo);
                if ($qty <= (float) $item->reorder_level) {
                    $lowStockCount++;
                }
            }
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
}
