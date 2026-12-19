<?php

namespace Modules\Finance\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class ExpenseDecidedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly string $expenseNumber,
        public readonly string $expenseTitle,
        public readonly int $amountKobo,
        public readonly string $entryType,
        public readonly User $actor,
        public readonly User $requester,
        public readonly string $decision,
        public readonly ?string $decisionNote = null,
    ) {}
}
