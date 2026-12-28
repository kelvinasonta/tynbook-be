<?php

namespace Modules\Finance\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Finance\Models\BankTransaction;
use Modules\Finance\Models\Expense;
use Modules\Finance\Models\IncomeEntry;
use Modules\Finance\Models\VirtualAccount;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Finance\Models\RecurringBill;

class FinanceOsService
{
    /**
     * @return array<string, mixed>
     */
    public function overview(?int $viewerId = null): array
    {
        $expenseAgg = Expense::query()
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN amount_kobo ELSE 0 END), 0) as total_expenses_kobo, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as pending_approvals_kobo, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_approvals_count, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as paid_expenses_kobo',
                [
                    Expense::STATUS_APPROVED,
                    Expense::STATUS_PAID,
                    Expense::STATUS_PENDING,
                    Expense::STATUS_PENDING,
                    Expense::STATUS_PAID,
                ]
            )
            ->first();

        $totalExpensesKobo = (int) ($expenseAgg->total_expenses_kobo ?? 0);
        $pendingApprovalsKobo = (int) ($expenseAgg->pending_approvals_kobo ?? 0);
        $pendingApprovalsCount = (int) ($expenseAgg->pending_approvals_count ?? 0);
        $paidExpensesKobo = (int) ($expenseAgg->paid_expenses_kobo ?? 0);

        $extraIncomeKobo = (int) IncomeEntry::where('status', '!=', 'void')->sum('amount_kobo');

        $bankAgg = BankTransaction::query()
            ->where('status', 'unreconciled')
            ->selectRaw(
                'COUNT(*) as unreconciled_count, '
                ."COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_kobo ELSE 0 END), 0) as unreconciled_credits_kobo, "
                ."COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount_kobo ELSE 0 END), 0) as unreconciled_debits_kobo"
            )
            ->first();

        $unreconciledCreditsKobo = (int) ($bankAgg->unreconciled_credits_kobo ?? 0);
        $unreconciledDebitsKobo = (int) ($bankAgg->unreconciled_debits_kobo ?? 0);
        $unreconciledCount = (int) ($bankAgg->unreconciled_count ?? 0);

        $recentExpenses = Expense::query()
            ->when($viewerId !== null, function ($q) use ($viewerId): void {
                $q->where(function ($sub) use ($viewerId): void {
                    $sub->where('status', '!=', Expense::STATUS_DRAFT)
                        ->orWhere('created_by', $viewerId);
                });
            })
            ->latest('expense_date')
            ->latest('id')
            ->limit(10)
            ->get();
        $incomeEntries = IncomeEntry::latest('received_date')->latest('id')->limit(10)->get();
        $virtualAccounts = VirtualAccount::latest('id')->limit(20)->get();
        $unreconciledTransactions = BankTransaction::where('status', 'unreconciled')
            ->latest('transaction_date')
            ->latest('id')
            ->limit(20)
            ->get();

        return [
            'summary' => [
                'total_expenses_kobo' => $totalExpensesKobo,
                'pending_approvals_kobo' => $pendingApprovalsKobo,
                'pending_approvals_count' => $pendingApprovalsCount,
                'paid_expenses_kobo' => $paidExpensesKobo,
                'extra_income_kobo' => $extraIncomeKobo,
                'unreconciled_credits_kobo' => $unreconciledCreditsKobo,
                'unreconciled_debits_kobo' => $unreconciledDebitsKobo,
                'unreconciled_count' => $unreconciledCount,
                'virtual_accounts_count' => (int) VirtualAccount::where('status', 'active')->count(),
            ],
            'recent_expenses' => $recentExpenses,
            'income_entries' => $incomeEntries,
            'virtual_accounts' => $virtualAccounts,
            'unreconciled_transactions' => $unreconciledTransactions,
        ];
    }

    public function paginateExpenses(
        string $status,
        string $category,
        string $search,
        int $perPage,
        ?string $entryType = null,
        ?int $viewerId = null
    ): LengthAwarePaginator {
        $status = trim($status);
        $category = trim($category);
        $search = trim($search);

        return Expense::query()
            ->when($viewerId !== null, function ($q) use ($viewerId): void {
                $q->where(function ($sub) use ($viewerId): void {
                    $sub->where('status', '!=', Expense::STATUS_DRAFT)
                        ->orWhere('created_by', $viewerId);
                });
            })
            ->when($entryType && $entryType !== 'all', fn ($q) => $q->where('entry_type', $entryType))
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($category !== '' && $category !== 'all', fn ($q) => $q->where('category', $category))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('expense_number', 'like', "%{$escaped}%")
                        ->orWhere('title', 'like', "%{$escaped}%")
                        ->orWhere('vendor_name', 'like', "%{$escaped}%")
                        ->orWhere('reference', 'like', "%{$escaped}%");
                });
            })
            ->latest('expense_date')
            ->latest('id')
            ->paginate($perPage);
    }

    public function paginateIncome(string $source, string $status, string $search, int $perPage): LengthAwarePaginator
    {
        $source = trim($source);
        $status = trim($status);
        $search = trim($search);

        return IncomeEntry::query()
            ->when($source !== '' && $source !== 'all', fn ($q) => $q->where('source', $source))
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('reference', 'like', "%{$escaped}%")
                        ->orWhere('title', 'like', "%{$escaped}%")
                        ->orWhere('source', 'like', "%{$escaped}%");
                });
            })
            ->latest('received_date')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return array{items: list<array<string, mixed>>, paginator: LengthAwarePaginator}
     */
    public function paginateVirtualAccounts(
        Business $business,
        string $status,
        mixed $customerId,
        string $search,
        int $perPage,
    ): array {
        $status = trim($status);
        $search = trim($search);

        $paginator = VirtualAccount::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($customerId !== null && $customerId !== '', fn ($q) => $q->where('customer_id', (int) $customerId))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('account_name', 'like', "%{$escaped}%")
                        ->orWhere('account_number', 'like', "%{$escaped}%")
                        ->orWhere('bank_name', 'like', "%{$escaped}%");
                });
            })
            ->latest('id')
            ->paginate($perPage);

        $customerIds = collect($paginator->items())
            ->pluck('customer_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $customers = $customerIds === []
            ? collect()
            : Customer::where('business_id', $business->id)
                ->whereIn('id', $customerIds)
                ->get(['id', 'name', 'company_name'])
                ->keyBy('id');

        $items = collect($paginator->items())->map(function (VirtualAccount $va) use ($customers): array {
            $data = $va->toArray();
            $customer = $va->customer_id ? $customers->get($va->customer_id) : null;
            $data['customer'] = $customer ? [
                'id' => $customer->id,
                'name' => $customer->name,
                'company_name' => $customer->company_name,
            ] : null;

            return $data;
        })->values()->all();

        return [
            'items' => $items,
            'paginator' => $paginator,
        ];
    }

    public function paginateBankTransactions(string $status, string $direction, string $search, int $perPage): LengthAwarePaginator
    {
        $status = trim($status);
        $direction = trim($direction);
        $search = trim($search);

        return BankTransaction::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($direction !== '' && $direction !== 'all', fn ($q) => $q->where('direction', $direction))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('external_ref', 'like', "%{$escaped}%")
                        ->orWhere('description', 'like', "%{$escaped}%")
                        ->orWhere('counterparty_name', 'like', "%{$escaped}%");
                });
            })
            ->latest('transaction_date')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     */
    public function nextSequenceNumber(string $prefix, string $modelClass, string $column): string
    {
        if (! preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
            throw new InvalidArgumentException('Invalid sequence column.');
        }

        $year = now()->format('Y');
        $escapedPrefix = SecurityHelpers::escapeLike($prefix);
        $pattern = "{$escapedPrefix}-{$year}-%";

        $existing = $modelClass::where($column, 'like', $pattern)
            ->orderByRaw("LENGTH({$column}) DESC")
            ->orderByDesc($column)
            ->limit(50)
            ->pluck($column);
        $maxSeq = 0;

        foreach ($existing as $num) {
            if (preg_match('/-(\d+)$/', (string) $num, $matches)) {
                $maxSeq = max($maxSeq, (int) $matches[1]);
            }
        }

        return sprintf('%s-%s-%04d', $prefix, $year, $maxSeq + 1);
    }

    public function generateUniqueNuban(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = '80'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
            if (! VirtualAccount::where('account_number', $candidate)->exists()) {
                return $candidate;
            }
        }

        return '80'.substr((string) (int) (microtime(true) * 10000), -8);
    }

    public function findExpenseOrFail(string|int $expenseId): Expense
    {
        $raw = trim((string) $expenseId);
        if (Str::isUuid($raw) || Str::isUlid($raw)) {
            return Expense::where('uuid', $raw)->firstOrFail();
        }

        return Expense::findOrFail((int) $raw);
    }

    public function findRecurringBillOrFail(string|int $billId): RecurringBill
    {
        $raw = trim((string) $billId);
        if (Str::isUuid($raw) || Str::isUlid($raw)) {
            return RecurringBill::where('uuid', $raw)->firstOrFail();
        }

        return RecurringBill::findOrFail((int) $raw);
    }
}
