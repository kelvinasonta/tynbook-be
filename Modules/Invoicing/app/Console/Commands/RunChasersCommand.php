<?php

namespace Modules\Invoicing\Console\Commands;

use Modules\Invoicing\Services\ChaserService;
use Illuminate\Console\Command;

class RunChasersCommand extends Command
{
    protected $signature = 'collectng:run-chasers';

    protected $description = 'Dispatch due automated WhatsApp/email payment reminders across all businesses';

    public function handle(ChaserService $chasers): int
    {
        $count = $chasers->runAutomatedChasers(null, (string) config('app.frontend_url', 'http://localhost:5173'));

        $this->info("CollectNG: Queued {$count} payment reminder(s).");

        return self::SUCCESS;
    }
}
