<?php

namespace Modules\Shared\Console\Commands;

use Modules\Workspace\Models\Business;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class RunTenantsProvisionCommand extends Command
{
    protected $signature = 'collectng:tenants-provision {--business= : Specific business ID to provision}';

    protected $description = 'Provision isolated database schemas/tables for CollectNG companies';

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
                $tenancy->provision($business);
                $count++;
            }
        });

        $this->info("Provisioned isolated tables for {$count} company workspace(s).");

        return self::SUCCESS;
    }
}
