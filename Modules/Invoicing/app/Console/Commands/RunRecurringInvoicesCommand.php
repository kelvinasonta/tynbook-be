<?php

namespace Modules\Invoicing\Console\Commands;

use Modules\Invoicing\Services\RecurringInvoiceService;
use Illuminate\Console\Command;

class RunRecurringInvoicesCommand extends Command
{
    protected $signature = 'collectng:run-recurring {--sync : Run synchronously instead of dispatching queued jobs}';

    protected $description = 'Generate or queue due recurring retainer invoices across all businesses';

    public function handle(RecurringInvoiceService $service): int
    {
        $sync = (bool) $this->option('sync');
        $frontendUrl = (string) config('app.frontend_url', 'http://localhost:5173');

        $count = $service->runDueSchedules(null, $frontendUrl, $sync);
        $verb = $sync ? 'Processed' : 'Queued';

        $this->info("CollectNG: {$verb} {$count} recurring invoice schedule(s).");

        return self::SUCCESS;
    }
}
