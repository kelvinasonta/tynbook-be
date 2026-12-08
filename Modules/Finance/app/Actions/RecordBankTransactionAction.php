<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\BankTransaction;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class RecordBankTransactionAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): BankTransaction
    {
        $tx = BankTransaction::create([
            'external_ref' => $validated['external_ref'] ?? null,
            'transaction_date' => $validated['transaction_date'],
            'direction' => $validated['direction'],
            'amount_kobo' => (int) $validated['amount_kobo'],
            'description' => $validated['description'],
            'counterparty_name' => $validated['counterparty_name'] ?? null,
            'status' => 'unreconciled',
        ]);

        $this->audit->log($business, $actor, 'bank_transaction.recorded', $tx, [
            'direction' => $tx->direction,
            'amount_kobo' => $tx->amount_kobo,
            'external_ref' => $tx->external_ref,
        ], $ipAddress);

        return $tx;
    }
}
