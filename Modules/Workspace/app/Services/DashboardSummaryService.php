<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;

class DashboardSummaryService
{
    /**
     * @return array<string, mixed>
     */
    public function summary(Business $business): array
    {
        $today = now()->startOfDay();
        $todayDate = $today->toDateString();
        $cutoff30 = $today->copy()->subDays(30)->toDateString();
        $cutoff60 = $today->copy()->subDays(60)->toDateString();
        $monthStart = now()->startOfMonth()->toDateTimeString();

        $effPayableExpr = '(CASE WHEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) > 0 '
            .'THEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) ELSE 0 END)';
        $balanceExpr = "(CASE WHEN ({$effPayableExpr} - COALESCE(paid_kobo, 0)) > 0 "
            ."THEN ({$effPayableExpr} - COALESCE(paid_kobo, 0)) ELSE 0 END)";

        $openBase = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE]);

        $openAgg = (clone $openBase)
            ->selectRaw(
                "COUNT(*) as open_invoices_count, "
                ."COALESCE(SUM({$balanceExpr}), 0) as total_receivables_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date < ? THEN {$balanceExpr} ELSE 0 END), 0) as overdue_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date >= ? THEN {$balanceExpr} ELSE 0 END), 0) as current_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date < ? AND due_date >= ? THEN {$balanceExpr} ELSE 0 END), 0) as days_1_30_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date < ? AND due_date >= ? THEN {$balanceExpr} ELSE 0 END), 0) as days_31_60_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date < ? THEN {$balanceExpr} ELSE 0 END), 0) as days_60_plus_kobo",
                [
                    $todayDate,
                    $todayDate,
                    $todayDate,
                    $cutoff30,
                    $cutoff30,
                    $cutoff60,
                    $cutoff60,
                ]
            )
            ->first();

        $totalReceivablesKobo = (int) ($openAgg->total_receivables_kobo ?? 0);
        $overdueKobo = (int) ($openAgg->overdue_kobo ?? 0);
        $openInvoicesCount = (int) ($openAgg->open_invoices_count ?? 0);
        $aging = [
            'current_kobo' => (int) ($openAgg->current_kobo ?? 0),
            'days_1_30_kobo' => (int) ($openAgg->days_1_30_kobo ?? 0),
            'days_31_60_kobo' => (int) ($openAgg->days_31_60_kobo ?? 0),
            'days_60_plus_kobo' => (int) ($openAgg->days_60_plus_kobo ?? 0),
        ];

        $paymentAgg = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->selectRaw(
                'COALESCE(SUM(amount_kobo), 0) as total_collected_kobo, '
                .'COALESCE(SUM(CASE WHEN paid_at >= ? THEN amount_kobo ELSE 0 END), 0) as collected_this_month_kobo',
                [$monthStart]
            )
            ->first();

        $collectedThisMonthKobo = (int) ($paymentAgg->collected_this_month_kobo ?? 0);
        $totalCollectedAllTimeKobo = (int) ($paymentAgg->total_collected_kobo ?? 0);

        $totalBilledAllTimeKobo = (int) Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->sum('net_payable_kobo');

        $collectionRate = $totalBilledAllTimeKobo > 0
            ? round(($totalCollectedAllTimeKobo / $totalBilledAllTimeKobo) * 100, 1)
            : 0.0;

        $pendingBase = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_PENDING);

        $pendingVerificationsCount = (int) (clone $pendingBase)->count();
        $pendingVerifications = (clone $pendingBase)
            ->with(['invoice:id,uuid,invoice_number,net_payable_kobo,early_discount_kobo,late_fee_kobo,paid_kobo', 'customer:id,uuid,name,company_name'])
            ->latest('paid_at')
            ->latest('id')
            ->limit(25)
            ->get();

        $priorityInvoices = (clone $openBase)
            ->with('customer:id,uuid,name,company_name,phone')
            ->orderBy('due_date')
            ->orderBy('id')
            ->limit(6)
            ->get();

        return [
            'metrics' => [
                'total_receivables_kobo' => $totalReceivablesKobo,
                'overdue_kobo' => $overdueKobo,
                'collected_this_month_kobo' => $collectedThisMonthKobo,
                'collection_rate_percent' => $collectionRate,
                'open_invoices_count' => $openInvoicesCount,
                'pending_verifications_count' => $pendingVerificationsCount,
            ],
            'aging' => $aging,
            'pending_verifications' => $pendingVerifications,
            'priority_invoices' => $priorityInvoices,
        ];
    }
}
