<?php

namespace Modules\Invoicing\Console\Commands;

use Modules\Invoicing\Services\PaymentTermsAdjustmentService;
use Illuminate\Console\Command;

class ApplyOverdueLateFeesCommand extends Command
{
    protected $signature = 'collectng:apply-late-fees';

    protected $description = 'Apply overdue late fees to eligible formal invoices past their grace period';

    public function handle(PaymentTermsAdjustmentService $terms): int
    {
        $count = $terms->applyOverdueLateFees();

        $this->info("CollectNG: Applied late fees to {$count} overdue invoice(s).");

        return self::SUCCESS;
    }
}
