<?php

namespace Modules\Invoicing\Console\Commands;

use Illuminate\Console\Command;
use Modules\Invoicing\Services\ScheduledInvoiceDispatcher;

class DispatchScheduledInvoicesCommand extends Command
{
    protected $signature = 'tynbook:dispatch-scheduled-invoices {--limit=100 : Maximum scheduled invoices to process per run}';

    protected $description = 'Issue and email due scheduled draft invoices across all businesses';

    public function handle(ScheduledInvoiceDispatcher $dispatcher): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $frontendUrl = (string) config('app.frontend_url', 'http://localhost:5173');

        $stats = $dispatcher->dispatchDue($frontendUrl, $limit);

        $this->info(sprintf(
            'TynBook: Processed %d scheduled invoice(s) — sent: %d, emailed: %d, held: %d, failed: %d.',
            $stats['processed'],
            $stats['sent'],
            $stats['emailed'],
            $stats['held'],
            $stats['failed'],
        ));

        return self::SUCCESS;
    }
}
