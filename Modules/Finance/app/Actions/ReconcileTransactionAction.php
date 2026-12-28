<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Payments\Models\Payment;
use Modules\Finance\Models\BankTransaction;
use Modules\Finance\Models\Expense;
use Modules\Finance\Models\IncomeEntry;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class ReconcileTransactionAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        int $transactionId,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): BankTransaction {
        $reconcileType = $validated['reconciled_type'] ?? ($validated['status'] === 'ignored' ? 'ignored' : null);
        abort_if($reconcileType === null, 422, 'Reconciliation target is required.');

        $targetId = $reconcileType === 'ignored' ? 0 : (int) ($validated['reconciled_id'] ?? 0);
        if ($reconcileType !== 'ignored') {
            abort_if($targetId <= 0, 422, 'reconciled_id is required when matching a transaction.');

            if ($reconcileType === 'payment') {
                $exists = Payment::where('business_id', $business->id)->whereKey($targetId)->exists();
                abort_if(! $exists, 404, 'Payment not found in this organization.');
            } elseif ($reconcileType === 'expense') {
                $expense = Expense::whereKey($targetId)->first();
                abort_if(! $expense, 404, 'Expense not found.');
                abort_if(
                    in_array($expense->status, [Expense::STATUS_DRAFT, Expense::STATUS_REJECTED], true),
                    422,
                    'Only pending, approved, or paid expenses can be reconciled against bank statements.'
                );
            } elseif ($reconcileType === 'income') {
                abort_if(! IncomeEntry::whereKey($targetId)->exists(), 404, 'Income entry not found.');
            }
        }

        $tx = DB::connection('tenant')->transaction(function () use ($transactionId, $reconcileType, $targetId, $actor): BankTransaction {
            $locked = BankTransaction::whereKey($transactionId)->lockForUpdate()->firstOrFail();

            abort_if(
                $locked->status === 'reconciled',
                422,
                'This bank transaction has already been reconciled.'
            );

            if ($reconcileType === 'ignored') {
                $locked->update([
                    'status' => 'ignored',
                    'reconciled_type' => null,
                    'reconciled_id' => null,
                    'reconciled_at' => now(),
                    'reconciled_by' => $actor->id,
                ]);
            } else {
                $locked->update([
                    'status' => 'reconciled',
                    'reconciled_type' => $reconcileType,
                    'reconciled_id' => $targetId,
                    'reconciled_at' => now(),
                    'reconciled_by' => $actor->id,
                ]);
            }

            return $locked->fresh();
        });

        $this->audit->log(
            $business,
            $actor,
            $reconcileType === 'ignored' ? 'bank_transaction.ignored' : 'bank_transaction.reconciled',
            $tx,
            $reconcileType === 'ignored'
                ? ['amount_kobo' => $tx->amount_kobo]
                : [
                    'reconciled_type' => $reconcileType,
                    'reconciled_id' => $targetId,
                    'amount_kobo' => $tx->amount_kobo,
                ],
            $ipAddress,
        );

        return $tx;
    }
}
