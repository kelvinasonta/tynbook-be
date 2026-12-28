<?php

namespace Modules\Finance\Actions;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Finance\Models\RecurringBill;
use Modules\Workspace\Models\Business;

class RunRecurringBillAction
{
    public function __construct(
        private readonly CreateExpenseAction $createExpense,
    ) {}

    public function toggle(RecurringBill $bill): RecurringBill
    {
        $bill->update(['is_active' => ! $bill->is_active]);

        return $bill->fresh();
    }

    /**
     * @return array{recurring_bill: RecurringBill, bill: mixed}
     */
    public function run(Business $business, User $actor, RecurringBill $bill, ?string $ip = null): array
    {
        return DB::connection('tenant')->transaction(function () use ($business, $actor, $bill, $ip): array {
            $lockedBill = RecurringBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if (! $lockedBill->is_active) {
                throw new InvalidArgumentException('This recurring bill schedule is paused. Resume it before generating a bill.');
            }

            $runDate = now()->toDateString();

            $created = $this->createExpense->execute($business, $actor, [
                'entry_type' => 'bill',
                'title' => $lockedBill->title,
                'category' => $lockedBill->category,
                'vendor_name' => $lockedBill->vendor_name,
                'amount_kobo' => $lockedBill->amount_kobo,
                'tax_kobo' => $lockedBill->tax_kobo,
                'wht_kobo' => $lockedBill->wht_kobo,
                'wht_rate_bps' => $lockedBill->wht_rate_bps,
                'expense_date' => $runDate,
                'due_date' => $lockedBill->next_run_date?->toDateString() ?? $runDate,
                'notes' => $lockedBill->notes,
            ], $ip);

            $nextDate = Carbon::parse($lockedBill->next_run_date ?? now());
            $nextDate = match ($lockedBill->frequency) {
                'weekly' => $nextDate->addWeek(),
                'quarterly' => $nextDate->addMonths(3),
                'yearly' => $nextDate->addYear(),
                default => $nextDate->addMonth(),
            };

            $lockedBill->update([
                'last_run_at' => now(),
                'next_run_date' => $nextDate->toDateString(),
            ]);

            return [
                'recurring_bill' => $lockedBill->fresh(),
                'bill' => $created['expense'] ?? null,
            ];
        });
    }

    public function delete(RecurringBill $bill): void
    {
        $bill->delete();
    }
}
