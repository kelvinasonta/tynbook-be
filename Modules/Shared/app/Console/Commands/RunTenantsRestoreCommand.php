<?php

namespace Modules\Shared\Console\Commands;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\TenantBackup;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class RunTenantsRestoreCommand extends Command
{
    protected $signature = 'collectng:tenants-restore {backup_id : Backup ID to restore}';

    protected $description = 'Restore an isolated company tenant backup snapshot';

    public function handle(TenantDatabaseManager $tenancy): int
    {
        $backup = TenantBackup::findOrFail((int) $this->argument('backup_id'));
        $business = Business::findOrFail($backup->business_id);

        $rows = $tenancy->restore($business, $backup);
        $this->info("Restored {$rows} row(s) into tenant schema for {$business->name}.");

        return self::SUCCESS;
    }
}
