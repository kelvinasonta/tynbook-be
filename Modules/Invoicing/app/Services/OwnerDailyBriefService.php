<?php

namespace Modules\Invoicing\Services;

use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Payments\Models\Payment;
use Modules\Shared\Services\Money;
use Modules\Workspace\Models\Business;

class OwnerDailyBriefService
{
    public function __construct(
        private readonly MetaCloudApiClient $metaClient,
    ) {}

    /**
     * @return array{
     *   yesterday_collected_kobo: int,
     *   yesterday_payments_count: int,
     *   due_today_count: int,
     *   due_today_kobo: int,
     *   overdue_count: int,
     *   overdue_kobo: int,
     *   pending_proofs_count: int,
     *   broken_promises_count: int,
     *   top_overdue: list<array{invoice_number: string, customer: string, amount_kobo: int}>
     * }
     */
    public function buildSummary(Business $business): array
    {
        $tz = $business->owner_daily_brief_timezone ?: ($business->timezone ?: 'Africa/Lagos');
        $todayLocal = now($tz)->startOfDay();
        $yesterdayStartUtc = $todayLocal->copy()->subDay()->utc();
        $yesterdayEndUtc = $todayLocal->copy()->utc();

        $yesterdayPayments = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where('paid_at', '>=', $yesterdayStartUtc)
            ->where('paid_at', '<', $yesterdayEndUtc)
            ->get(['amount_kobo']);

        $dueTodayInvoices = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
            ->whereDate('due_date', $todayLocal->toDateString())
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->get(['net_payable_kobo', 'paid_kobo', 'early_discount_kobo', 'late_fee_kobo']);

        $overdueInvoices = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->where(function ($q) use ($todayLocal): void {
                $q->where('status', Invoice::STATUS_OVERDUE)
                    ->orWhere(function ($sub) use ($todayLocal): void {
                        $sub->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
                            ->whereDate('due_date', '<', $todayLocal->toDateString());
                    });
            })
            ->with('customer:id,name,company_name')
            ->orderByDesc('net_payable_kobo')
            ->get();

        $pendingProofsCount = Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_PENDING)
            ->count();

        $brokenPromisesCount = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotNull('promise_broken_notified_at')
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->count();

        return [
            'yesterday_collected_kobo' => (int) $yesterdayPayments->sum('amount_kobo'),
            'yesterday_payments_count' => $yesterdayPayments->count(),
            'due_today_count' => $dueTodayInvoices->count(),
            'due_today_kobo' => (int) $dueTodayInvoices->sum(fn (Invoice $inv) => (int) $inv->balance_kobo),
            'overdue_count' => $overdueInvoices->count(),
            'overdue_kobo' => (int) $overdueInvoices->sum(fn (Invoice $inv) => (int) $inv->balance_kobo),
            'pending_proofs_count' => $pendingProofsCount,
            'broken_promises_count' => $brokenPromisesCount,
            'top_overdue' => $overdueInvoices->take(3)->map(fn (Invoice $inv) => [
                'invoice_number' => $inv->invoice_number,
                'customer' => $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer'),
                'amount_kobo' => (int) $inv->balance_kobo,
            ])->values()->all(),
        ];
    }

    public function sendBrief(Business $business): bool
    {
        $business->loadMissing('owner');
        $owner = $business->owner;
        if (! $owner || ! $owner->whatsapp_phone || ! $owner->whatsapp_verified_at) {
            return false;
        }

        $summary = $this->buildSummary($business);

        $lines = [
            "Good morning! *{$business->name}* Collections Brief:",
            '• Yesterday: '.Money::formatNaira($summary['yesterday_collected_kobo'])." ({$summary['yesterday_payments_count']} payment(s))",
            "• Due today: {$summary['due_today_count']} invoice(s) (".Money::formatNaira($summary['due_today_kobo']).')',
            "• Overdue: {$summary['overdue_count']} invoice(s) (".Money::formatNaira($summary['overdue_kobo']).')',
        ];

        if ($summary['pending_proofs_count'] > 0) {
            $lines[] = "• Pending transfer proofs to verify: {$summary['pending_proofs_count']}";
        }
        if ($summary['broken_promises_count'] > 0) {
            $lines[] = "• Missed payment promises: {$summary['broken_promises_count']}";
        }

        $result = $this->metaClient->sendInteractiveButtons(
            business: $business,
            toPhone: $owner->whatsapp_phone,
            body: implode("\n", $lines),
            buttons: [
                ['id' => "brief:review_overdue:{$business->uuid}", 'title' => 'Review Overdue'],
                ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'],
            ],
            headerText: 'Daily Collections Brief',
            dispatchType: 'owner_brief',
            relatedType: Business::class,
            relatedId: $business->id,
        );

        return $result->success;
    }
}
