<?php

namespace Modules\Operations\Services;

use Modules\Workspace\Models\Business;
use Modules\Operations\Models\EmployeeProfile;
use Modules\Finance\Models\Expense;
use Modules\Operations\Models\PayrollItem;
use Modules\Operations\Models\PayrollRun;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PayrollService
{
    public function __construct(
        private readonly OperationsService $operations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Compute monthly Nigerian statutory deductions (Pension 8%/10%, NHF 2.5%, PAYE PITA brackets).
     *
     * @return array{
     *   allowances_kobo: int,
     *   gross_pay_kobo: int,
     *   paye_tax_kobo: int,
     *   pension_employee_kobo: int,
     *   pension_employer_kobo: int,
     *   nhf_kobo: int,
     *   total_deductions_kobo: int,
     *   net_pay_kobo: int
     * }
     */
    public function calculateStatutory(
        int $baseKobo,
        int $housingKobo,
        int $transportKobo,
        int $otherAllowanceKobo,
        int $bonusKobo,
        int $otherDeductionsKobo,
        bool $payeEnabled,
        bool $pensionEnabled,
        bool $nhfEnabled,
    ): array {
        $baseKobo = max(0, $baseKobo);
        $housingKobo = max(0, $housingKobo);
        $transportKobo = max(0, $transportKobo);
        $otherAllowanceKobo = max(0, $otherAllowanceKobo);
        $bonusKobo = max(0, $bonusKobo);
        $otherDeductionsKobo = max(0, $otherDeductionsKobo);

        $allowancesKobo = $housingKobo + $transportKobo + $otherAllowanceKobo;
        $grossKobo = $baseKobo + $allowancesKobo + $bonusKobo;

        // PRA 2014: 8% employee, 10% employer on (Basic + Housing + Transport)
        $pensionableKobo = $baseKobo + $housingKobo + $transportKobo;
        $pensionEmployee = $pensionEnabled ? (int) round($pensionableKobo * 0.08) : 0;
        $pensionEmployer = $pensionEnabled ? (int) round($pensionableKobo * 0.10) : 0;

        // NHF: 2.5% of Basic Salary
        $nhfKobo = $nhfEnabled ? (int) round($baseKobo * 0.025) : 0;

        // PITA PAYE (annualized, then divided by 12)
        $payeMonthly = 0;
        if ($payeEnabled && $grossKobo > 0) {
            $annualGross = $grossKobo * 12;
            $annualPension = $pensionEmployee * 12;
            $annualNhf = $nhfKobo * 12;

            // CRA = max(₦200,000, 1% of gross) + 20% of gross (in kobo: ₦200,000 = 20_000_000 kobo)
            $cra = max(20_000_000, (int) round($annualGross * 0.01)) + (int) round($annualGross * 0.20);
            $taxable = max(0, $annualGross - $cra - $annualPension - $annualNhf);

            if ($taxable <= 0) {
                // Minimum tax 1% of annual gross
                $annualTax = (int) round($annualGross * 0.01);
            } else {
                $brackets = [
                    [30_000_000, 0.07],   // First ₦300k @ 7%
                    [30_000_000, 0.11],   // Next ₦300k @ 11%
                    [50_000_000, 0.15],   // Next ₦500k @ 15%
                    [50_000_000, 0.19],   // Next ₦500k @ 19%
                    [160_000_000, 0.21],  // Next ₦1.6m @ 21%
                    [PHP_INT_MAX, 0.24],  // Above ₦3.2m @ 24%
                ];
                $remaining = $taxable;
                $annualTax = 0;
                foreach ($brackets as [$limit, $rate]) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $slice = min($remaining, $limit);
                    $annualTax += (int) round($slice * $rate);
                    $remaining -= $slice;
                }
            }
            $payeMonthly = (int) round($annualTax / 12);
        }

        $totalDeductions = $payeMonthly + $pensionEmployee + $nhfKobo + $otherDeductionsKobo;
        $netPay = max(0, $grossKobo - $totalDeductions);

        return [
            'allowances_kobo' => $allowancesKobo,
            'gross_pay_kobo' => $grossKobo,
            'paye_tax_kobo' => $payeMonthly,
            'pension_employee_kobo' => $pensionEmployee,
            'pension_employer_kobo' => $pensionEmployer,
            'nhf_kobo' => $nhfKobo,
            'total_deductions_kobo' => $totalDeductions,
            'net_pay_kobo' => $netPay,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCompensation(Business $business, User $actor, int $userId, array $data, ?string $ip = null): EmployeeProfile
    {
        $isMember = $business->owner_id === $userId || $business->users()->where('users.id', $userId)->exists();
        if (! $isMember) {
            throw new InvalidArgumentException('Selected user does not belong to this organization.');
        }

        $profile = EmployeeProfile::withTrashed()->firstOrNew(['user_id' => $userId]);
        if ($profile->trashed()) {
            $profile->restore();
        }

        $profile->fill([
            'base_salary_kobo' => (int) ($data['base_salary_kobo'] ?? 0),
            'housing_allowance_kobo' => (int) ($data['housing_allowance_kobo'] ?? 0),
            'transport_allowance_kobo' => (int) ($data['transport_allowance_kobo'] ?? 0),
            'other_allowance_kobo' => (int) ($data['other_allowance_kobo'] ?? 0),
            'bank_name' => $data['bank_name'] ?? null,
            'bank_account_number' => $data['bank_account_number'] ?? null,
            'bank_account_name' => $data['bank_account_name'] ?? null,
            'tax_id' => $data['tax_id'] ?? null,
            'pension_pin' => $data['pension_pin'] ?? null,
            'paye_enabled' => array_key_exists('paye_enabled', $data)
                ? (bool) $data['paye_enabled']
                : ($profile->exists ? (bool) $profile->paye_enabled : true),
            'pension_enabled' => array_key_exists('pension_enabled', $data)
                ? (bool) $data['pension_enabled']
                : ($profile->exists ? (bool) $profile->pension_enabled : true),
            'nhf_enabled' => array_key_exists('nhf_enabled', $data)
                ? (bool) $data['nhf_enabled']
                : ($profile->exists ? (bool) $profile->nhf_enabled : false),
        ])->save();

        $this->audit->log($business, $actor, 'payroll.compensation_updated', $profile, [
            'target_user_id' => $userId,
            'base_salary_kobo' => $profile->base_salary_kobo,
        ], $ip);

        return $profile->fresh('department');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRun(Business $business, User $actor, array $data, ?string $ip = null): PayrollRun
    {
        $employees = $this->operations->listEmployees($business);
        $selectedIds = isset($data['user_ids']) && is_array($data['user_ids'])
            ? array_values(array_unique(array_map('intval', $data['user_ids'])))
            : null;

        /** @var PayrollRun $run */
        $run = DB::transaction(fn (): PayrollRun => DB::connection('tenant')->transaction(function () use ($business, $employees, $selectedIds, $data, $actor): PayrollRun {
            // Lock parent business row to serialize payroll run sequence numbering.
            Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $eligibleEmployees = [];
            foreach ($employees as $emp) {
                $uid = (int) $emp['user_id'];
                if ($selectedIds !== null && ! in_array($uid, $selectedIds, true)) {
                    continue;
                }
                /** @var EmployeeProfile|null $profile */
                $profile = $emp['profile'];
                $base = (int) ($profile?->base_salary_kobo ?? 0);
                $housing = (int) ($profile?->housing_allowance_kobo ?? 0);
                $transport = (int) ($profile?->transport_allowance_kobo ?? 0);
                $other = (int) ($profile?->other_allowance_kobo ?? 0);

                if ($selectedIds === null && ($base + $housing + $transport + $other) <= 0) {
                    continue;
                }

                $eligibleEmployees[] = [
                    'emp' => $emp,
                    'profile' => $profile,
                    'uid' => $uid,
                    'base' => $base,
                    'housing' => $housing,
                    'transport' => $transport,
                    'other' => $other,
                ];
            }

            if ($eligibleEmployees === []) {
                throw new InvalidArgumentException(
                    $selectedIds !== null
                        ? 'No matching organization employees found for the selected staff list.'
                        : 'No salaried staff found. Configure employee compensation before creating a payroll run.'
                );
            }

            $seq = PayrollRun::count() + 1;
            $runNumber = sprintf('PAY-%s-%04d', now()->format('Ym'), $seq);
            while (PayrollRun::where('run_number', $runNumber)->exists()) {
                $seq++;
                $runNumber = sprintf('PAY-%s-%04d', now()->format('Ym'), $seq);
            }

            $created = PayrollRun::create([
                'run_number' => $runNumber,
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'pay_date' => $data['pay_date'],
                'status' => 'draft',
                'created_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($eligibleEmployees as $entry) {
                $emp = $entry['emp'];
                /** @var EmployeeProfile|null $profile */
                $profile = $entry['profile'];

                $calc = $this->calculateStatutory(
                    baseKobo: $entry['base'],
                    housingKobo: $entry['housing'],
                    transportKobo: $entry['transport'],
                    otherAllowanceKobo: $entry['other'],
                    bonusKobo: 0,
                    otherDeductionsKobo: 0,
                    payeEnabled: (bool) ($profile?->paye_enabled ?? true),
                    pensionEnabled: (bool) ($profile?->pension_enabled ?? true),
                    nhfEnabled: (bool) ($profile?->nhf_enabled ?? false),
                );

                PayrollItem::create([
                    'payroll_run_id' => $created->id,
                    'user_id' => $entry['uid'],
                    'employee_name' => (string) $emp['name'],
                    'employee_code' => $profile?->employee_code,
                    'job_title' => $profile?->job_title,
                    'base_salary_kobo' => $entry['base'],
                    'allowances_kobo' => $calc['allowances_kobo'],
                    'bonus_kobo' => 0,
                    'gross_pay_kobo' => $calc['gross_pay_kobo'],
                    'paye_tax_kobo' => $calc['paye_tax_kobo'],
                    'pension_employee_kobo' => $calc['pension_employee_kobo'],
                    'pension_employer_kobo' => $calc['pension_employer_kobo'],
                    'nhf_kobo' => $calc['nhf_kobo'],
                    'other_deductions_kobo' => 0,
                    'total_deductions_kobo' => $calc['total_deductions_kobo'],
                    'net_pay_kobo' => $calc['net_pay_kobo'],
                    'bank_name' => $profile?->bank_name,
                    'bank_account_number' => $profile?->bank_account_number,
                ]);
            }

            $this->recalculateRunTotals($created);

            return $created->fresh('items');
        }));

        $this->audit->log($business, $actor, 'payroll.run_created', $run, [
            'run_number' => $run->run_number,
            'total_net_kobo' => $run->total_net_kobo,
        ], $ip);

        return $run;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePayrollItem(int $runId, int $itemId, array $data): PayrollRun
    {
        return DB::connection('tenant')->transaction(function () use ($runId, $itemId, $data): PayrollRun {
            $run = PayrollRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'draft') {
                throw new InvalidArgumentException('Only draft payroll runs can be modified.');
            }

            $item = PayrollItem::where('payroll_run_id', $run->id)->whereKey($itemId)->lockForUpdate()->firstOrFail();
            $profile = EmployeeProfile::where('user_id', $item->user_id)->first();

            $bonus = isset($data['bonus_kobo']) ? (int) $data['bonus_kobo'] : (int) $item->bonus_kobo;
            $otherDed = isset($data['other_deductions_kobo']) ? (int) $data['other_deductions_kobo'] : (int) $item->other_deductions_kobo;

            $calc = $this->calculateStatutory(
                baseKobo: (int) $item->base_salary_kobo,
                housingKobo: (int) ($profile?->housing_allowance_kobo ?? $item->allowances_kobo),
                transportKobo: $profile ? (int) $profile->transport_allowance_kobo : 0,
                otherAllowanceKobo: $profile ? (int) $profile->other_allowance_kobo : 0,
                bonusKobo: $bonus,
                otherDeductionsKobo: $otherDed,
                payeEnabled: (bool) ($profile?->paye_enabled ?? true),
                pensionEnabled: (bool) ($profile?->pension_enabled ?? true),
                nhfEnabled: (bool) ($profile?->nhf_enabled ?? false),
            );

            $item->forceFill([
                'allowances_kobo' => $calc['allowances_kobo'],
                'bonus_kobo' => $bonus,
                'other_deductions_kobo' => $otherDed,
                'gross_pay_kobo' => $calc['gross_pay_kobo'],
                'paye_tax_kobo' => $calc['paye_tax_kobo'],
                'pension_employee_kobo' => $calc['pension_employee_kobo'],
                'pension_employer_kobo' => $calc['pension_employer_kobo'],
                'nhf_kobo' => $calc['nhf_kobo'],
                'total_deductions_kobo' => $calc['total_deductions_kobo'],
                'net_pay_kobo' => $calc['net_pay_kobo'],
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $item->notes,
            ])->save();

            $this->recalculateRunTotals($run);

            return $run->fresh('items');
        });
    }

    public function approveRun(Business $business, User $actor, int $runId, ?string $ip = null): PayrollRun
    {
        /** @var PayrollRun $run */
        $run = DB::connection('tenant')->transaction(function () use ($runId, $actor): PayrollRun {
            $locked = PayrollRun::with('items')->whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException('Only draft payroll runs can be approved.');
            }
            if ($locked->items->isEmpty()) {
                throw new InvalidArgumentException('Cannot approve an empty payroll run.');
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            return $locked->fresh('items');
        });

        $this->audit->log($business, $actor, 'payroll.run_approved', $run, [
            'run_number' => $run->run_number,
            'total_net_kobo' => $run->total_net_kobo,
        ], $ip);

        return $run;
    }

    public function markPaid(Business $business, User $actor, int $runId, bool $recordExpense = true, ?string $ip = null): PayrollRun
    {
        /** @var PayrollRun $run */
        $run = DB::connection('tenant')->transaction(function () use ($runId, $recordExpense, $actor): PayrollRun {
            $locked = PayrollRun::with('items')->whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved') {
                throw new InvalidArgumentException('Only approved payroll runs can be marked as paid.');
            }

            $expenseId = $locked->expense_id;
            if ($recordExpense && ! $expenseId) {
                $totalPayrollCost = (int) $locked->total_gross_kobo + (int) $locked->total_pension_employer_kobo;
                $expense = Expense::create([
                    'expense_number' => sprintf('EXP-%s-%04d', now()->format('Y'), Expense::count() + 1),
                    'title' => "Payroll Run {$locked->run_number}",
                    'category' => 'payroll',
                    'vendor_name' => 'Staff Payroll & Statutory',
                    'amount_kobo' => $totalPayrollCost,
                    'tax_kobo' => (int) $locked->total_paye_kobo,
                    'expense_date' => $locked->pay_date ?? now()->toDateString(),
                    'payment_method' => 'bank_transfer',
                    'reference' => $locked->run_number,
                    'status' => Expense::STATUS_PAID,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'paid_at' => now(),
                    'created_by' => $actor->id,
                    'notes' => "Auto-recorded payroll ({$locked->items->count()} staff)",
                ]);
                $expenseId = $expense->id;
            }

            $locked->forceFill([
                'status' => 'paid',
                'paid_at' => now(),
                'expense_id' => $expenseId,
            ])->save();

            return $locked->fresh('items');
        });

        $this->audit->log($business, $actor, 'payroll.run_paid', $run, [
            'run_number' => $run->run_number,
            'total_net_kobo' => $run->total_net_kobo,
            'expense_id' => $run->expense_id,
        ], $ip);

        return $run;
    }

    public function deleteRun(Business $business, User $actor, int $runId, ?string $ip = null): void
    {
        $runSnapshot = DB::connection('tenant')->transaction(function () use ($runId): array {
            $locked = PayrollRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException('Only draft payroll runs can be deleted.');
            }

            $snapshot = [
                'id' => $locked->id,
                'run_number' => $locked->run_number,
                'total_net_kobo' => $locked->total_net_kobo,
            ];

            $locked->items()->delete();
            $locked->delete();

            return $snapshot;
        });

        $this->audit->log($business, $actor, 'payroll.run_deleted', null, $runSnapshot, $ip);
    }

    private function recalculateRunTotals(PayrollRun $run): void
    {
        $items = PayrollItem::where('payroll_run_id', $run->id)->get();
        $run->forceFill([
            'total_gross_kobo' => (int) $items->sum('gross_pay_kobo'),
            'total_deductions_kobo' => (int) $items->sum('total_deductions_kobo'),
            'total_paye_kobo' => (int) $items->sum('paye_tax_kobo'),
            'total_pension_employee_kobo' => (int) $items->sum('pension_employee_kobo'),
            'total_pension_employer_kobo' => (int) $items->sum('pension_employer_kobo'),
            'total_net_kobo' => (int) $items->sum('net_pay_kobo'),
        ])->save();
    }
}
