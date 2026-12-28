<?php

namespace App\Actions\Admin;

use Modules\Auth\Models\User;
use Modules\Shared\Models\TenantBackup;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class TriggerCompanyBackupAction
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, Business $business, ?string $notes, ?string $ipAddress = null): TenantBackup
    {
        $backup = $this->tenancy->backup(
            $business,
            $admin,
            $notes ?? 'Super Admin manual backup',
        );

        $this->audit->log($business, $admin, 'admin.tenant_backup_created', $backup, [
            'tables_count' => $backup->tables_count,
            'size_bytes' => $backup->size_bytes,
        ], $ipAddress);

        return $backup;
    }
}
