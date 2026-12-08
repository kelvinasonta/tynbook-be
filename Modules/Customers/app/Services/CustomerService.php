<?php

namespace Modules\Customers\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Customers\Services\CreditLimitService;
use Modules\Shared\Support\SecurityHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    private const EFFECTIVE_PAYABLE_SQL = 'CASE WHEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) > 0 THEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) ELSE 0 END';

    public function __construct(
        private readonly CreditLimitService $creditLimits,
    ) {}

    public function paginateForBusiness(
        Business $business,
        string $search,
        int $perPage,
        ?string $view = null
    ): LengthAwarePaginator {
        $search = trim($search);
        $perPage = max(1, min(100, $perPage));
        $effectiveExpr = self::EFFECTIVE_PAYABLE_SQL;
        $balanceExpr = "CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END";

        return Customer::where('business_id', $business->id)
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->when($view === 'active', fn ($q) => $q->whereHas('invoices', fn ($iq) => $iq->where('document_type', 'invoice')->whereNotIn('status', ['draft', 'void'])))
            ->when($view === 'overdue', fn ($q) => $q->whereHas('invoices', fn ($iq) => $iq->where('document_type', 'invoice')->where('status', 'overdue')))
            ->when($view === 'unpaid', fn ($q) => $q->whereHas('invoices', fn ($iq) => $iq->where('document_type', 'invoice')->whereIn('status', ['sent', 'partial', 'overdue'])->whereRaw("paid_kobo < ({$effectiveExpr})")))
            ->when($view === 'settled', fn ($q) => $q->whereDoesntHave('invoices', fn ($iq) => $iq->where('document_type', 'invoice')->whereIn('status', ['sent', 'partial', 'overdue'])->whereRaw("paid_kobo < ({$effectiveExpr})")))
            ->when($view === 'credit_limited', fn ($q) => $q->where('credit_limit_kobo', '>', 0))
            ->when($view === 'business', fn ($q) => $q->whereNotNull('company_name')->where('company_name', '!=', ''))
            ->when($view === 'individual', fn ($q) => $q->where(fn ($sub) => $sub->whereNull('company_name')->orWhere('company_name', '')))
            ->withCount(['invoices' => fn ($q) => $q->where('document_type', 'invoice')])
            ->withSum(['invoices as total_billed_kobo' => fn ($q) => $q->where('document_type', 'invoice')->whereNotIn('status', ['draft', 'void'])], DB::raw($effectiveExpr))
            ->withSum(['invoices as total_paid_kobo' => fn ($q) => $q->where('document_type', 'invoice')->whereNotIn('status', ['draft', 'void'])], 'paid_kobo')
            ->withSum(['invoices as outstanding_kobo' => fn ($q) => $q->where('document_type', 'invoice')->whereIn('status', ['sent', 'partial', 'overdue'])], DB::raw($balanceExpr))
            ->withSum(['invoices as pending_approval_exposure_kobo' => fn ($q) => $q->where('document_type', 'invoice')->where('status', 'draft')->where('credit_approval_status', 'pending_approval')], 'net_payable_kobo')
            ->orderBy('name')
            ->paginate($perPage)
            ->through(function (Customer $c) use ($business) {
                $billed = (int) ($c->total_billed_kobo ?? 0);
                $paid = (int) ($c->total_paid_kobo ?? 0);
                $outstanding = (int) ($c->outstanding_kobo ?? 0);
                $c->setAttribute('total_billed_kobo', $billed);
                $c->setAttribute('total_paid_kobo', $paid);
                $c->setAttribute('outstanding_kobo', $outstanding);
                $c->setAttribute('pending_approval_exposure_kobo', (int) ($c->pending_approval_exposure_kobo ?? 0));
                $c->setAttribute('effective_credit_limit_mode', $this->creditLimits->effectiveMode($business, $c));

                return $c;
            });
    }

    public function loadProfileWithExposure(Business $business, Customer $customer): Customer
    {
        $customer->load([
            'invoices' => fn ($q) => $q->select([
                'id',
                'uuid',
                'customer_id',
                'document_type',
                'invoice_number',
                'public_token',
                'issue_date',
                'due_date',
                'total_kobo',
                'net_payable_kobo',
                'early_discount_enabled',
                'early_discount_rate',
                'early_discount_deadline',
                'early_discount_kobo',
                'late_fee_kobo',
                'paid_kobo',
                'status',
                'approval_status',
                'paid_at',
            ])->latest('issue_date')->latest('id')->limit(200),
            'payments' => fn ($q) => $q->select([
                'id',
                'uuid',
                'business_id',
                'invoice_id',
                'customer_id',
                'amount_kobo',
                'method',
                'status',
                'reference',
                'paid_at',
                'created_at',
            ])->with([
                'invoice:id,uuid,invoice_number',
                'receipt:id,uuid,payment_id,receipt_number,public_token',
            ])->latest('paid_at')->latest('id')->limit(30),
        ]);

        $today = now()->startOfDay();
        $todayStr = $today->toDateString();
        $d30Str = $today->copy()->subDays(30)->toDateString();
        $d60Str = $today->copy()->subDays(60)->toDateString();
        $effectiveExpr = self::EFFECTIVE_PAYABLE_SQL;
        $balanceExpr = "CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END";

        $countsAndTotals = DB::table('invoices')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->selectRaw('SUM(CASE WHEN document_type = ? THEN 1 ELSE 0 END) as invoices_count', [Invoice::DOC_INVOICE])
            ->selectRaw('SUM(CASE WHEN document_type IN (?, ?) THEN 1 ELSE 0 END) as quotes_count', [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA])
            ->selectRaw('COALESCE(SUM(CASE WHEN document_type = ? AND status NOT IN (?, ?) THEN ('.$effectiveExpr.') ELSE 0 END), 0) as total_billed_kobo', [Invoice::DOC_INVOICE, Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->selectRaw('COALESCE(SUM(CASE WHEN document_type = ? AND status NOT IN (?, ?) THEN paid_kobo ELSE 0 END), 0) as total_paid_kobo', [Invoice::DOC_INVOICE, Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->first();

        $agingRow = DB::table('invoices')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NULL OR DATE(due_date) >= ? THEN ({$balanceExpr}) ELSE 0 END), 0) as current_kobo", [$todayStr])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balanceExpr}) ELSE 0 END), 0) as days_1_30_kobo", [$todayStr, $d30Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? AND DATE(due_date) >= ? THEN ({$balanceExpr}) ELSE 0 END), 0) as days_31_60_kobo", [$d30Str, $d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(due_date) < ? THEN ({$balanceExpr}) ELSE 0 END), 0) as days_60_plus_kobo", [$d60Str])
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$balanceExpr}) > 0 AND due_date IS NOT NULL AND DATE(due_date) < ? THEN 1 ELSE 0 END), 0) as overdue_count", [$todayStr])
            ->first();

        $aging = [
            'current_kobo' => (int) ($agingRow?->current_kobo ?? 0),
            'days_1_30_kobo' => (int) ($agingRow?->days_1_30_kobo ?? 0),
            'days_31_60_kobo' => (int) ($agingRow?->days_31_60_kobo ?? 0),
            'days_60_plus_kobo' => (int) ($agingRow?->days_60_plus_kobo ?? 0),
        ];
        $overdueKobo = $aging['days_1_30_kobo'] + $aging['days_31_60_kobo'] + $aging['days_60_plus_kobo'];
        $overdueCount = (int) ($agingRow?->overdue_count ?? 0);

        $paidDates = DB::table('invoices')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotNull('paid_at')
            ->whereNotNull('issue_date')
            ->latest('paid_at')
            ->limit(500)
            ->get(['issue_date', 'paid_at']);

        $avgDaysToPay = $paidDates->isNotEmpty()
            ? (int) round($paidDates->avg(static fn (object $row): int => max(
                0,
                (int) Carbon::parse((string) $row->issue_date)->diffInDays(Carbon::parse((string) $row->paid_at))
            )))
            : null;

        $lastPayment = $customer->payments->firstWhere('status', Payment::STATUS_CONFIRMED);

        $customer->setAttribute('outstanding_kobo', $this->creditLimits->outstandingExposureKobo($customer));
        $customer->setAttribute('pending_approval_exposure_kobo', $this->creditLimits->pendingApprovalExposureKobo($customer));
        $customer->setAttribute('effective_credit_limit_mode', $this->creditLimits->effectiveMode($business, $customer));
        $customer->setAttribute('total_billed_kobo', (int) ($countsAndTotals?->total_billed_kobo ?? 0));
        $customer->setAttribute('total_paid_kobo', (int) ($countsAndTotals?->total_paid_kobo ?? 0));
        $customer->setAttribute('overdue_kobo', $overdueKobo);
        $customer->setAttribute('overdue_count', $overdueCount);
        $customer->setAttribute('invoices_count', (int) ($countsAndTotals?->invoices_count ?? 0));
        $customer->setAttribute('quotes_count', (int) ($countsAndTotals?->quotes_count ?? 0));
        $customer->setAttribute('avg_days_to_pay', $avgDaysToPay);
        $customer->setAttribute('last_payment_at', $lastPayment?->paid_at?->toIso8601String());
        $customer->setAttribute('aging', $aging);
        $customer->setAttribute('whatsapp_number', $customer->whatsappDigits());

        return $customer;
    }

    /**
     * @return array<string, mixed>
     */
    public function checkCreditLimit(Business $business, Customer $customer, User $user, int $proposedAmountKobo, ?int $excludeInvoiceId = null): array
    {
        $evaluation = $this->creditLimits->evaluate(
            $business,
            $customer,
            $proposedAmountKobo,
            $excludeInvoiceId,
        );

        return [
            'credit_check' => $evaluation,
            'is_owner' => $this->creditLimits->isOwner($business, $user),
            'can_override' => $this->creditLimits->canOverrideInMode($business, $user, $evaluation['effective_mode']),
            'requires_owner_approval' => $evaluation['effective_mode'] === CreditLimitService::MODE_OWNER_APPROVAL,
        ];
    }
}
