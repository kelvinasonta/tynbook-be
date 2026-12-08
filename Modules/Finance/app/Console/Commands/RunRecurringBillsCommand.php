<?php

namespace Modules\Finance\Console\Commands;

use Modules\Finance\Actions\CreateExpenseAction;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\RecurringBill;
use Modules\Auth\Models\User;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\ModuleManager;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RunRecurringBillsCommand extends Command
{
    protected $signature = 'collectng:run-recurring-bills {--business= : Specific business ID or UUID}';

    protected $description = 'Generate due vendor bills from active recurring bill schedules across businesses';

    public function handle(
        TenantDatabaseManager $tenancy,
        ModuleManager $modules,
        EntitlementService $entitlements,
        CreateExpenseAction $createExpenseAction,
    ): int {
        $businessOption = $this->option('business');
        $query = Business::query()->where('status', 'active');

        if ($businessOption !== null && $businessOption !== '') {
            $raw = trim((string) $businessOption);
            if (Str::isUuid($raw)) {
                $query->where('uuid', $raw);
            } else {
                $query->whereKey((int) $raw);
            }
        }

        $today = now()->toDateString();
        $generatedCount = 0;

        $query->chunkById(50, function ($businesses) use (
            $tenancy,
            $modules,
            $entitlements,
            $createExpenseAction,
            $today,
            &$generatedCount
        ): void {
            foreach ($businesses as $business) {
                if (! $modules->isEnabled($business, 'finance') || ! $entitlements->canUseRecurringInvoices($business)) {
                    continue;
                }

                $tenancy->runForBusiness($business, function () use (
                    $business,
                    $createExpenseAction,
                    $today,
                    &$generatedCount
                ): void {
                    if (! Schema::connection('tenant')->hasTable('recurring_bills')) {
                        return;
                    }

                    $dueBills = RecurringBill::query()
                        ->where('is_active', true)
                        ->whereDate('next_run_date', '<=', $today)
                        ->orderBy('next_run_date')
                        ->orderBy('id')
                        ->get(['id']);

                    foreach ($dueBills as $dueBill) {
                        $created = DB::connection('tenant')->transaction(function () use (
                            $business,
                            $dueBill,
                            $createExpenseAction,
                            $today
                        ): bool {
                            $locked = RecurringBill::whereKey($dueBill->id)->lockForUpdate()->first();
                            if (! $locked || ! $locked->is_active || $locked->next_run_date === null) {
                                return false;
                            }

                            $scheduledDate = $locked->next_run_date->toDateString();
                            if ($scheduledDate > $today) {
                                return false;
                            }

                            $actor = $locked->created_by ? User::find($locked->created_by) : null;
                            if (! $actor) {
                                $actor = $business->owner;
                            }
                            if (! $actor) {
                                return false;
                            }

                            $createExpenseAction->execute($business, $actor, [
                                'entry_type' => 'bill',
                                'title' => $locked->title,
                                'category' => $locked->category,
                                'vendor_name' => $locked->vendor_name,
                                'amount_kobo' => $locked->amount_kobo,
                                'tax_kobo' => $locked->tax_kobo,
                                'wht_kobo' => $locked->wht_kobo ?? 0,
                                'wht_rate_bps' => $locked->wht_rate_bps ?? 0,
                                'expense_date' => $today,
                                'due_date' => $scheduledDate,
                                'notes' => $locked->notes,
                            ]);

                            $nextDate = Carbon::parse($scheduledDate)->startOfDay();
                            $nextDate = match ($locked->frequency) {
                                'weekly' => $nextDate->addWeek(),
                                'quarterly' => $nextDate->addMonthsNoOverflow(3),
                                'yearly' => $nextDate->addYearNoOverflow(),
                                default => $nextDate->addMonthNoOverflow(),
                            };

                            $locked->update([
                                'last_run_at' => now(),
                                'next_run_date' => $nextDate->toDateString(),
                            ]);

                            return true;
                        });

                        if ($created) {
                            $generatedCount++;
                        }
                    }
                });
            }
        });

        $this->info("CollectNG: Generated {$generatedCount} recurring vendor bill(s).");

        return self::SUCCESS;
    }
}
