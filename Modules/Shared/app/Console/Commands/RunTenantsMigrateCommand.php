<?php

namespace Modules\Shared\Console\Commands;

use Modules\Workspace\Models\Business;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class RunTenantsMigrateCommand extends Command
{
    protected $signature = 'collectng:tenants-migrate {--business= : Specific business ID}';

    protected $description = 'Run tenant schema migrations across all provisioned company databases';

    public function handle(TenantDatabaseManager $tenancy): int
    {
        $businessId = $this->option('business');
        $query = Business::query()->where('status', '!=', 'archived');
        if ($businessId !== null && $businessId !== '') {
            $query->whereKey((int) $businessId);
        }

        $count = 0;
        $query->chunkById(50, function ($businesses) use ($tenancy, &$count): void {
            foreach ($businesses as $business) {
                $tenancy->ensureProvisioned($business);
                $tenancy->migrateTenant($business);
                $count++;
            }
        });

        $this->info("Migrated isolated schema tables for {$count} company workspace(s).");

        return self::SUCCESS;
    }
}
