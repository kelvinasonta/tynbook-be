<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\TenantBackup;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\ModuleManager;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class ModuleWorkspaceService
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Business $business): array
    {
        $enabledKeys = $this->modules->enabledFor($business);
        $catalog = array_map(function (array $item) use ($enabledKeys): array {
            $item['enabled'] = in_array($item['key'], $enabledKeys, true);

            return $item;
        }, $this->modules->catalog());

        return [
            'modules' => $catalog,
            'enabled_modules' => $enabledKeys,
            'tenancy' => [
                'driver' => $this->tenancy->defaultDriver(),
                'schema' => $business->tenant_schema ?? $this->tenancy->schemaName($business),
                'provisioned_at' => $business->tenant_provisioned_at?->toIso8601String(),
                'tables_count' => count($this->tenancy->listTables($business)),
            ],
        ];
    }

    /**
     * @param  list<string>  $enabledModules
     * @return array<string, mixed>
     */
    public function updateEnabledModules(Business $business, User $actor, array $enabledModules, ?string $ipAddress = null): array
    {
        $updated = $this->modules->updateEnabledModules($business, $enabledModules);

        $this->audit->log($updated, $actor, 'modules.updated', $updated, [
            'enabled_modules' => $updated->enabled_modules,
        ], $ipAddress);

        return [
            'enabled_modules' => $this->modules->enabledFor($updated),
            'business' => $updated,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function tenancyDetails(Business $business): array
    {
        $tables = $this->tenancy->listTables($business);
        $indexes = $this->tenancy->listIndexes($business);
        $backups = TenantBackup::where('business_id', $business->id)
            ->latest('id')
            ->limit(25)
            ->get();

        return [
            'driver' => $this->tenancy->defaultDriver(),
            'schema' => $business->tenant_schema ?? $this->tenancy->schemaName($business),
            'provisioned_at' => $business->tenant_provisioned_at?->toIso8601String(),
            'tables' => $tables,
            'indexes_count' => count($indexes),
            'backups' => $backups,
        ];
    }

    public function createBackup(Business $business, User $actor, string $notes, ?string $ipAddress = null): TenantBackup
    {
        $backup = $this->tenancy->backup($business, $actor, $notes);

        $this->audit->log($business, $actor, 'tenant.backup_created', $backup, [
            'tables_count' => $backup->tables_count,
            'size_bytes' => $backup->size_bytes,
        ], $ipAddress);

        return $backup;
    }

    public function restoreBackup(Business $business, TenantBackup $backup, User $actor, ?string $ipAddress = null): int
    {
        $rows = $this->tenancy->restore($business, $backup);

        $this->audit->log($business, $actor, 'tenant.backup_restored', $backup, [
            'restored_rows' => $rows,
        ], $ipAddress);

        return $rows;
    }
}
