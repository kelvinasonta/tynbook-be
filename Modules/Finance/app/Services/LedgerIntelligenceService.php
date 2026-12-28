<?php

namespace Modules\Finance\Services;

use Carbon\Carbon;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Services\Money;
use Modules\Workspace\Models\Business;

/**
 * Shared, AI-independent ledger & receivables intelligence service.
 * Any module (Assistant, Workspace, Invoicing, Finance, Operations, CRM)
 * can inject this directly without routing through the AI assistant.
 */
class LedgerIntelligenceService
{
    /**
     * SQL expression for effective payable amount in kobo.
     */
    private const EFF_PAYABLE_EXPR = '(CASE WHEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) > 0 THEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) ELSE 0 END)';

    /**
     * @return array<string, mixed>
     */
    public function getReceivablesSnapshot(Business $business): array
    {
        $today = now()->startOfDay();
        $todayDate = $today->toDateString();
        $dueSoonDate = $today->copy()->addDays(7)->toDateString();
        $monthStart = now()->startOfMonth()->toDateTimeString();

        $balanceExpr = '(CASE WHEN ('.self::EFF_PAYABLE_EXPR.' - COALESCE(paid_kobo, 0)) > 0 THEN ('.self::EFF_PAYABLE_EXPR.' - COALESCE(paid_kobo, 0)) ELSE 0 END)';

        $openBase = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE]);

        $agg = (clone $openBase)
            ->selectRaw(
                "COUNT(*) as open_invoices_count, "
                ."COALESCE(SUM({$balanceExpr}), 0) as total_receivables_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count, "
                ."COALESCE(SUM(CASE WHEN due_date < ? THEN {$balanceExpr} ELSE 0 END), 0) as overdue_kobo, "
                ."COALESCE(SUM(CASE WHEN due_date >= ? AND due_date <= ? THEN 1 ELSE 0 END), 0) as due_soon_count, "
                ."COALESCE(SUM(CASE WHEN due_date >= ? AND due_date <= ? THEN {$balanceExpr} ELSE 0 END), 0) as due_soon_kobo",
                [$todayDate, $todayDate, $todayDate, $dueSoonDate, $todayDate, $dueSoonDate]
            )
            ->first();

        $draftCount = (int) Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_DRAFT)
            ->count();

        $pendingVerificationsCount = (int) Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_PENDING)
            ->count();

        $collectedThisMonthKobo = (int) Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where('paid_at', '>=', $monthStart)
            ->sum('amount_kobo');

        $topOverdue = (clone $openBase)
            ->where('due_date', '<', $todayDate)
            ->with('customer:id,uuid,name,company_name,phone,email')
            ->orderBy('due_date')
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->map(function (Invoice $inv) use ($today): array {
                $due = $inv->due_date ? Carbon::parse($inv->due_date)->startOfDay() : $today;
                $daysOverdue = max(1, (int) $due->diffInDays($today));
                $customerName = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');

                return [
                    'uuid' => $inv->uuid,
                    'invoice_number' => $inv->invoice_number,
                    'customer_name' => $customerName,
                    'customer_email' => $inv->customer?->email,
                    'customer_phone' => $inv->customer?->phone,
                    'balance_kobo' => (int) $inv->balance_kobo,
                    'days_overdue' => $daysOverdue,
                    'recommended_action' => $daysOverdue >= 14 ? 'escalate_followup' : 'send_reminder',
                ];
            })
            ->values()
            ->all();

        return [
            'open_invoices_count' => (int) ($agg->open_invoices_count ?? 0),
            'overdue_count' => (int) ($agg->overdue_count ?? 0),
            'due_soon_count' => (int) ($agg->due_soon_count ?? 0),
            'draft_count' => $draftCount,
            'pending_verifications_count' => $pendingVerificationsCount,
            'total_receivables_kobo' => (int) ($agg->total_receivables_kobo ?? 0),
            'overdue_kobo' => (int) ($agg->overdue_kobo ?? 0),
            'due_soon_kobo' => (int) ($agg->due_soon_kobo ?? 0),
            'collected_this_month_kobo' => $collectedThisMonthKobo,
            'top_overdue' => $topOverdue,
        ];
    }

    /**
     * Returns prioritized, permission-aware ledger insights for dashboards, workflows, or Judith.
     *
     * @param  array<int, string>|null  $permissions
     * @return array<int, array<string, mixed>>
     */
    public function getProactiveInsights(Business $business, ?array $permissions = null): array
    {
        $invoicingEnabled = (bool) config('features.invoicing', true);
        $paymentsEnabled = (bool) config('features.payments', true);
        if (! $invoicingEnabled && ! $paymentsEnabled) {
            return [];
        }

        $canViewInvoices = $invoicingEnabled && ($permissions === null || in_array('invoices.view', $permissions, true));
        $canViewPayments = $paymentsEnabled && ($permissions === null || in_array('payments.view', $permissions, true));
        if (! $canViewInvoices && ! $canViewPayments) {
            return [];
        }

        $snapshot = $this->getReceivablesSnapshot($business);
        $insights = [];

        if ($canViewInvoices && $snapshot['overdue_count'] > 0) {
            $insights[] = [
                'key' => 'overdue_followups',
                'severity' => 'high',
                'title' => sprintf('%d overdue invoice%s', $snapshot['overdue_count'], $snapshot['overdue_count'] === 1 ? '' : 's'),
                'summary' => sprintf(
                    '%s is past due across %d invoice%s.',
                    Money::formatNaira($snapshot['overdue_kobo']),
                    $snapshot['overdue_count'],
                    $snapshot['overdue_count'] === 1 ? '' : 's'
                ),
                'route' => '/invoices?status=overdue',
                'count' => $snapshot['overdue_count'],
                'amount_kobo' => $snapshot['overdue_kobo'],
                'suggested_action' => 'send_overdue_reminders',
            ];
        }

        if ($canViewPayments && $snapshot['pending_verifications_count'] > 0) {
            $insights[] = [
                'key' => 'pending_payment_verifications',
                'severity' => 'medium',
                'title' => sprintf('%d payment%s awaiting verification', $snapshot['pending_verifications_count'], $snapshot['pending_verifications_count'] === 1 ? '' : 's'),
                'summary' => 'Review pending transfer submissions to confirm settlement and issue receipts.',
                'route' => '/payments',
                'count' => $snapshot['pending_verifications_count'],
                'amount_kobo' => 0,
                'suggested_action' => 'review_pending_payments',
            ];
        }

        if ($canViewInvoices && $snapshot['due_soon_count'] > 0) {
            $insights[] = [
                'key' => 'due_soon_reminders',
                'severity' => 'medium',
                'title' => sprintf('%d invoice%s due within 7 days', $snapshot['due_soon_count'], $snapshot['due_soon_count'] === 1 ? '' : 's'),
                'summary' => sprintf(
                    '%s due soon — proactive reminders help prevent late settlement.',
                    Money::formatNaira($snapshot['due_soon_kobo'])
                ),
                'route' => '/chasers',
                'count' => $snapshot['due_soon_count'],
                'amount_kobo' => $snapshot['due_soon_kobo'],
                'suggested_action' => 'schedule_due_soon_reminders',
            ];
        }

        if ($canViewInvoices && $snapshot['draft_count'] > 0) {
            $insights[] = [
                'key' => 'draft_invoices_ready',
                'severity' => 'low',
                'title' => sprintf('%d draft invoice%s ready to send', $snapshot['draft_count'], $snapshot['draft_count'] === 1 ? '' : 's'),
                'summary' => 'Finalize and issue saved drafts to start payment tracking.',
                'route' => '/invoices?status=draft',
                'count' => $snapshot['draft_count'],
                'amount_kobo' => 0,
                'suggested_action' => 'review_draft_invoices',
            ];
        }

        return $insights;
    }

    /**
     * Computes customer credit & overdue risk directly from the invoice ledger.
     *
     * @return array<string, mixed>
     */
    public function getCustomerRiskSummary(Business $business, int $customerId): array
    {
        $today = now()->startOfDay();
        $todayDate = $today->toDateString();

        $invoices = Invoice::where('business_id', $business->id)
            ->where('customer_id', $customerId)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->get();

        $openCount = 0;
        $overdueCount = 0;
        $paidCount = 0;
        $openBalanceKobo = 0;
        $overdueKobo = 0;
        $maxDaysOverdue = 0;

        foreach ($invoices as $inv) {
            if ($inv->status === Invoice::STATUS_PAID) {
                $paidCount++;
                continue;
            }

            $balance = (int) $inv->balance_kobo;
            if ($balance <= 0) {
                continue;
            }

            $openCount++;
            $openBalanceKobo += $balance;

            if ($inv->due_date && $inv->due_date < $todayDate) {
                $overdueCount++;
                $overdueKobo += $balance;
                $days = max(1, (int) Carbon::parse($inv->due_date)->startOfDay()->diffInDays($today));
                $maxDaysOverdue = max($maxDaysOverdue, $days);
            }
        }

        $riskTier = 'healthy';
        if ($overdueKobo > 0 && $maxDaysOverdue >= 30) {
            $riskTier = 'high_risk';
        } elseif ($overdueCount > 0) {
            $riskTier = 'watch';
        }

        return [
            'customer_id' => $customerId,
            'open_invoices_count' => $openCount,
            'overdue_invoices_count' => $overdueCount,
            'paid_invoices_count' => $paidCount,
            'open_balance_kobo' => $openBalanceKobo,
            'overdue_kobo' => $overdueKobo,
            'max_days_overdue' => $maxDaysOverdue,
            'risk_tier' => $riskTier,
        ];
    }

    /**
     * Emits normalized domain automation signals for Workflows, schedulers, or external modules.
     *
     * @return array<int, array<string, mixed>>
     */
    public function evaluateAutomationSignals(Business $business): array
    {
        $snapshot = $this->getReceivablesSnapshot($business);
        $signals = [];

        foreach ($snapshot['top_overdue'] as $item) {
            $signals[] = [
                'event' => 'ledger.invoice_overdue',
                'entity_type' => 'invoice',
                'entity_uuid' => $item['uuid'],
                'severity' => $item['days_overdue'] >= 14 ? 'high' : 'medium',
                'payload' => $item,
            ];
        }

        if ($snapshot['pending_verifications_count'] > 0) {
            $signals[] = [
                'event' => 'ledger.payments_pending_verification',
                'entity_type' => 'business',
                'entity_uuid' => $business->uuid,
                'severity' => 'medium',
                'payload' => [
                    'pending_verifications_count' => $snapshot['pending_verifications_count'],
                ],
            ];
        }

        return $signals;
    }
}
