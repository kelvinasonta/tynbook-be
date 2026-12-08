<?php

namespace Modules\Shared\Console\Commands;

use Modules\Workspace\Models\Business;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class RunTenantsBackupCommand extends Command
{
    protected $signature = 'collectng:tenants-backup {business_id : Business ID to back up}';

    protected $description = 'Create a portable backup snapshot of a company isolated tenant tables';

    public function handle(TenantDatabaseManager $tenancy): int
    {
        $business = Business::findOrFail((int) $this->argument('business_id'));
        $backup = $tenancy->backup($business, null, 'Scheduled CLI backup');

        $this->info("Backup #{$backup->id} created ({$backup->tables_count} tables, {$backup->size_bytes} bytes).");

        return self::SUCCESS;
    }
}
