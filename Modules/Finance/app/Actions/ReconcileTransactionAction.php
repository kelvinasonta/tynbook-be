<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\Tenant\BankTransaction;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\IncomeEntry;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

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

        $tx = BankTransaction::whereKey($transactionId)->firstOrFail();

        if ($reconcileType === 'ignored') {
            $tx->update([
                'status' => 'ignored',
                'reconciled_type' => null,
                'reconciled_id' => null,
                'reconciled_at' => now(),
                'reconciled_by' => $actor->id,
            ]);

            $this->audit->log($business, $actor, 'bank_transaction.ignored', $tx, [
                'amount_kobo' => $tx->amount_kobo,
            ], $ipAddress);

            return $tx->fresh();
        }

        $targetId = (int) ($validated['reconciled_id'] ?? 0);
        abort_if($targetId <= 0, 422, 'reconciled_id is required when matching a transaction.');

        if ($reconcileType === 'payment') {
            $exists = Payment::where('business_id', $business->id)->whereKey($targetId)->exists();
            abort_if(! $exists, 404, 'Payment not found in this organization.');
        } elseif ($reconcileType === 'expense') {
            abort_if(! Expense::whereKey($targetId)->exists(), 404, 'Expense not found.');
        } elseif ($reconcileType === 'income') {
            abort_if(! IncomeEntry::whereKey($targetId)->exists(), 404, 'Income entry not found.');
        }

        $tx->update([
            'status' => 'reconciled',
            'reconciled_type' => $reconcileType,
            'reconciled_id' => $targetId,
            'reconciled_at' => now(),
            'reconciled_by' => $actor->id,
        ]);

        $this->audit->log($business, $actor, 'bank_transaction.reconciled', $tx, [
            'reconciled_type' => $reconcileType,
            'reconciled_id' => $targetId,
            'amount_kobo' => $tx->amount_kobo,
        ], $ipAddress);

        return $tx->fresh();
    }
}
