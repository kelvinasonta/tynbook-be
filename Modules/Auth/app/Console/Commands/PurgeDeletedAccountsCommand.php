<?php

namespace Modules\Auth\Console\Commands;

use Illuminate\Console\Command;
use Modules\Auth\Actions\PurgeDeletedAccountsAction;

class PurgeDeletedAccountsCommand extends Command
{
    protected $signature = 'tynbook:purge-deleted-accounts {--days=30 : Grace period in days after soft-deletion}';

    protected $description = 'Anonymize PII and revoke credentials for soft-deleted user accounts past the retention window';

    public function handle(PurgeDeletedAccountsAction $purgeDeletedAccounts): int
    {
        $purged = $purgeDeletedAccounts->execute((int) $this->option('days'));

        $this->info("Anonymized {$purged} soft-deleted account(s).");

        return self::SUCCESS;
    }
}
