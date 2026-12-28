<?php

namespace App\Actions\Admin;

use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class TriggerCompanyMigrateAction
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(User $admin, Business $business, ?string $ipAddress = null): array
    {
        $provisioned = $this->tenancy->ensureProvisioned($business);
        $exitCode = $this->tenancy->migrateTenant($provisioned);
        $tables = $this->tenancy->listTables($provisioned);

        $this->audit->log($provisioned, $admin, 'admin.tenant_migrated', $provisioned, [
            'exit_code' => $exitCode,
            'tables_count' => count($tables),
        ], $ipAddress);

        return [
            'exit_code' => $exitCode,
            'tables' => $tables,
            'tables_count' => count($tables),
            'message' => 'Tenant migrations completed.',
        ];
    }
}
