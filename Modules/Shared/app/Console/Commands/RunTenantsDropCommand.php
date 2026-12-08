<?php

namespace Modules\Shared\Console\Commands;

use Modules\Workspace\Models\Business;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class RunTenantsDropCommand extends Command
{
    protected $signature = 'collectng:tenants-drop {business_id : Business ID whose isolated tenant schema will be dropped} {--force : Skip confirmation}';

    protected $description = 'Drop isolated tenant schema/tables when archiving or deleting a company';

    public function handle(TenantDatabaseManager $tenancy): int
    {
        $business = Business::findOrFail((int) $this->argument('business_id'));

        if (! $this->option('force') && ! $this->confirm("Drop isolated tenant schema for {$business->name}?")) {
            return self::INVALID;
        }

        $tenancy->dropTenantSchema($business);
        $business->update(['status' => 'archived']);

        $this->warn("Dropped isolated tenant schema for {$business->name}.");

        return self::SUCCESS;
    }
}
