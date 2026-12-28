<?php

namespace Modules\Shared\Services\Tenancy;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\TenantBackup;
use Modules\Auth\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class TenantDatabaseManager
{
    private ?Business $currentBusiness = null;

    private ?int $configuredBusinessId = null;

    private ?string $configuredDriver = null;

    private ?string $configuredTarget = null;

    public function __construct(
        private readonly DatabaseManager $db,
    ) {}

    public static function currentBusiness(): ?Business
    {
        return app(self::class)->getCurrentBusiness();
    }

    public function getCurrentBusiness(): ?Business
    {
        return $this->currentBusiness;
    }

    public function resetState(): void
    {
        $this->currentBusiness = null;
        $this->configuredBusinessId = null;
        $this->configuredDriver = null;
        $this->configuredTarget = null;
        $this->db->purge('tenant');
    }

    public static function resetTestingTenants(): void
    {
        app(self::class)->resetState();

        $dir = self::testingTenantsDir();
        if (File::isDirectory($dir)) {
            File::cleanDirectory($dir);
        }
    }

    private static function testingTenantsDir(): string
    {
        return storage_path('framework/testing/tenants' . DIRECTORY_SEPARATOR . 'pid_' . getmypid());
    }

    public function schemaName(Business $business): string
    {
        $id = (int) $business->id;
        if ($id <= 0) {
            throw new InvalidArgumentException('Invalid business ID for tenant schema.');
        }

        if (
            is_string($business->tenant_schema)
            && $business->tenant_schema !== ''
            && preg_match('/^[a-z][a-z0-9_]{1,62}$/', $business->tenant_schema)
        ) {
            return $business->tenant_schema;
        }

        if ($business->exists) {
            $persistedSchema = Business::whereKey($business->id)->value('tenant_schema');
            if (is_string($persistedSchema) && $persistedSchema !== '' && preg_match('/^[a-z][a-z0-9_]{1,62}$/', $persistedSchema)) {
                $business->forceFill(['tenant_schema' => $persistedSchema]);

                return $persistedSchema;
            }
        }

        $slug = Str::slug((string) $business->name, '_');
        $slug = preg_replace('/[^a-z0-9_]+/', '_', strtolower($slug)) ?? '';
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_');
        if ($slug === '') {
            $slug = 'workspace';
        }
        $slug = rtrim(substr($slug, 0, 52), '_') ?: 'workspace';

        do {
            $suffix = strtolower(Str::random(7));
            $schema = "db_{$slug}_{$suffix}";
        } while (Business::where('tenant_schema', $schema)->exists());

        if (! preg_match('/^db_[a-z0-9_]+_[a-z0-9]{7}$/', $schema)) {
            throw new RuntimeException('Unsafe tenant schema name.');
        }

        $business->forceFill(['tenant_schema' => $schema]);
        if ($business->exists) {
            $business->save();
        }

        return $schema;
    }

    public function sqlitePath(Business $business): string
    {
        $folder = app()->environment('testing')
            ? self::testingTenantsDir()
            : storage_path('app/tenants');

        if (! File::isDirectory($folder)) {
            File::makeDirectory($folder, 0755, true);
        }

        $schema = $this->schemaName($business);

        return $folder . DIRECTORY_SEPARATOR . "{$schema}.sqlite";
    }

    public function defaultDriver(): string
    {
        $central = (string) config('database.default', 'sqlite');

        return match ($central) {
            'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            default => 'sqlite',
        };
    }

    public function configureConnection(Business $business): string
    {
        $driver = $this->defaultDriver();
        $schema = $this->schemaName($business);
        $target = in_array($driver, ['pgsql', 'mysql'], true) ? $schema : $this->sqlitePath($business);
        $hasTenantConnection = array_key_exists('tenant', $this->db->getConnections());

        if (
            $this->configuredBusinessId === $business->id
            && $this->configuredDriver === $driver
            && $this->configuredTarget === $target
            && $hasTenantConnection
            && ($driver !== 'sqlite' || file_exists($target))
        ) {
            $this->currentBusiness = $business;

            return 'tenant';
        }

        if ($driver === 'pgsql') {
            $central = (array) config('database.connections.pgsql', []);
            $previousTenant = (array) config('database.connections.tenant', []);
            $samePgEndpoint = $hasTenantConnection
                && $this->configuredDriver === 'pgsql'
                && ($previousTenant['host'] ?? null) === ($central['host'] ?? null)
                && ($previousTenant['port'] ?? null) === ($central['port'] ?? null)
                && ($previousTenant['database'] ?? null) === ($central['database'] ?? null)
                && ($previousTenant['username'] ?? null) === ($central['username'] ?? null);

            Config::set('database.connections.tenant', array_merge($central, [
                'driver' => 'pgsql',
                'search_path' => "{$schema},public",
                'prefix' => '',
            ]));

            if (! $samePgEndpoint) {
                $this->db->purge('tenant');
            }

            $this->db->connection('tenant')->statement("SET search_path TO \"{$schema}\", public");
        } elseif ($driver === 'mysql') {
            $central = (array) config('database.connections.mysql', []);
            $previousTenant = (array) config('database.connections.tenant', []);
            $sameMysqlEndpoint = $hasTenantConnection
                && $this->configuredDriver === 'mysql'
                && ($previousTenant['host'] ?? null) === ($central['host'] ?? null)
                && ($previousTenant['port'] ?? null) === ($central['port'] ?? null)
                && ($previousTenant['username'] ?? null) === ($central['username'] ?? null);

            Config::set('database.connections.tenant', array_merge($central, [
                'driver' => 'mysql',
                'database' => $schema,
                'prefix' => '',
            ]));

            if (! $sameMysqlEndpoint) {
                $this->db->purge('tenant');
            }

            $this->db->connection('tenant')->statement("USE `{$schema}`");
        } else {
            if (! file_exists($target)) {
                touch($target);
            }
            Config::set('database.connections.tenant', [
                'driver' => 'sqlite',
                'database' => $target,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
            $this->db->purge('tenant');
            $this->db->connection('tenant')->statement('PRAGMA foreign_keys = ON');
        }

        $this->currentBusiness = $business;
        $this->configuredBusinessId = $business->id;
        $this->configuredDriver = $driver;
        $this->configuredTarget = $target;

        return 'tenant';
    }

    public function ensureProvisioned(Business $business): Business
    {
        $driver = $this->defaultDriver();

        if ($driver === 'pgsql' || $driver === 'mysql') {
            if ($business->tenant_provisioned_at !== null) {
                $this->configureConnection($business);

                return $business;
            }
        } else {
            $path = $this->sqlitePath($business);
            if ($business->tenant_provisioned_at !== null && file_exists($path) && filesize($path) > 0) {
                $this->configureConnection($business);

                return $business;
            }
        }

        return $this->provision($business);
    }

    public function provision(Business $business): Business
    {
        $driver = $this->defaultDriver();
        $schema = $this->schemaName($business);

        if ($driver === 'pgsql') {
            $this->db->connection('pgsql')->statement("CREATE SCHEMA IF NOT EXISTS \"{$schema}\"");
        } elseif ($driver === 'mysql') {
            $this->db->connection('mysql')->statement(
                "CREATE DATABASE IF NOT EXISTS `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
        } else {
            $path = $this->sqlitePath($business);
            if (! file_exists($path)) {
                touch($path);
            }
        }

        $this->configureConnection($business);
        $this->migrateTenant($business);

        $defaultModules = collect(config('modules.modules', []))
            ->filter(fn(array $mod) => (bool) ($mod['default_enabled'] ?? false))
            ->keys()
            ->values()
            ->all();

        $updates = [
            'tenant_schema' => $schema,
            'tenant_provisioned_at' => $business->tenant_provisioned_at ?? now(),
        ];

        if ($business->enabled_modules === null) {
            $updates['enabled_modules'] = $defaultModules;
        }

        $business->forceFill($updates)->save();

        return $business->fresh();
    }

    public function migrateTenant(Business $business): int
    {
        $this->configureConnection($business);

        return Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);
    }

    public function runForBusiness(Business $business, callable $callback): mixed
    {
        $previous = $this->currentBusiness;
        $this->ensureProvisioned($business);

        try {
            return $callback();
        } finally {
            if ($previous && $previous->id !== $business->id) {
                $this->configureConnection($previous);
            } elseif (! $previous) {
                $this->resetState();
            }
        }
    }

    /**
     * @return list<string>
     */
    public function listTables(Business $business): array
    {
        $this->ensureProvisioned($business);
        $driver = $this->defaultDriver();
        $schema = $this->schemaName($business);

        if ($driver === 'pgsql') {
            $rows = $this->db->connection('tenant')->select(
                "SELECT tablename FROM pg_tables WHERE schemaname = ? ORDER BY tablename",
                [$schema]
            );

            return array_values(array_map(fn($r) => (string) $r->tablename, $rows));
        }

        if ($driver === 'mysql') {
            $rows = $this->db->connection('tenant')->select(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name',
                [$schema]
            );

            return array_values(array_map(fn($r) => (string) ($r->table_name ?? $r->TABLE_NAME ?? ''), $rows));
        }

        $rows = $this->db->connection('tenant')->select(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );

        return array_values(array_map(fn($r) => (string) $r->name, $rows));
    }

    /**
     * @return list<array{table: string, name: string}>
     */
    public function listIndexes(Business $business): array
    {
        $this->ensureProvisioned($business);
        $driver = $this->defaultDriver();
        $schema = $this->schemaName($business);

        if ($driver === 'pgsql') {
            $rows = $this->db->connection('tenant')->select(
                "SELECT tablename, indexname FROM pg_indexes WHERE schemaname = ? ORDER BY tablename, indexname",
                [$schema]
            );

            return array_values(array_map(fn($r) => [
                'table' => (string) $r->tablename,
                'name' => (string) $r->indexname,
            ], $rows));
        }

        if ($driver === 'mysql') {
            $rows = $this->db->connection('tenant')->select(
                'SELECT table_name, index_name FROM information_schema.statistics WHERE table_schema = ? GROUP BY table_name, index_name ORDER BY table_name, index_name',
                [$schema]
            );

            return array_values(array_map(fn($r) => [
                'table' => (string) ($r->table_name ?? $r->TABLE_NAME ?? ''),
                'name' => (string) ($r->index_name ?? $r->INDEX_NAME ?? ''),
            ], $rows));
        }

        $rows = $this->db->connection('tenant')->select(
            "SELECT tbl_name, name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY tbl_name, name"
        );

        return array_values(array_map(fn($r) => [
            'table' => (string) $r->tbl_name,
            'name' => (string) $r->name,
        ], $rows));
    }

    public function backup(Business $business, ?User $actor = null, ?string $notes = null): TenantBackup
    {
        $this->ensureProvisioned($business);
        $tables = array_values(array_filter(
            $this->listTables($business),
            fn(string $table) => $table !== 'migrations'
        ));

        $conn = $this->db->connection('tenant');
        $dump = [
            'version' => 1,
            'business_id' => $business->id,
            'business_name' => $business->name,
            'schema' => $this->schemaName($business),
            'driver' => $this->defaultDriver(),
            'backed_up_at' => now()->toIso8601String(),
            'tables' => [],
        ];

        foreach ($tables as $table) {
            $rows = $conn->table($table)->get()->map(fn($r) => (array) $r)->all();
            $dump['tables'][$table] = $rows;
        }

        $folder = app()->environment('testing')
            ? storage_path('framework/testing/tenant_backups')
            : storage_path('app/private/tenants/backups');

        if (! File::isDirectory($folder)) {
            File::makeDirectory($folder, 0755, true);
        }

        $filename = sprintf('tenant_%d_%s.json', $business->id, now()->format('Ymd_His_u'));
        $fullPath = $folder . DIRECTORY_SEPARATOR . $filename;
        $encoded = json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to serialize tenant backup.');
        }

        File::put($fullPath, $encoded);

        return TenantBackup::create([
            'business_id' => $business->id,
            'created_by' => $actor?->id,
            'driver' => $this->defaultDriver(),
            'disk_path' => $fullPath,
            'size_bytes' => strlen($encoded),
            'tables_count' => count($tables),
            'status' => 'completed',
            'notes' => $notes,
        ]);
    }

    public function restore(Business $business, TenantBackup $backup): int
    {
        if ($backup->business_id !== $business->id) {
            throw new InvalidArgumentException('Backup does not belong to this organization.');
        }

        if (! file_exists($backup->disk_path)) {
            throw new RuntimeException('Tenant backup archive file is missing.');
        }

        $raw = File::get($backup->disk_path);
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! isset($decoded['tables']) || ! is_array($decoded['tables'])) {
            throw new RuntimeException('Invalid tenant backup archive format.');
        }

        $this->ensureProvisioned($business);
        $conn = $this->db->connection('tenant');
        $driver = $this->defaultDriver();
        $allowedTables = array_flip($this->listTables($business));
        $restoredRows = 0;

        try {
            if ($driver === 'sqlite') {
                $conn->statement('PRAGMA foreign_keys = OFF');
            } elseif ($driver === 'mysql') {
                $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            }

            $conn->transaction(function () use ($conn, $decoded, $allowedTables, $driver, &$restoredRows): void {
                $tables = $decoded['tables'];

                // Delete in reverse order cleanly before inserting in topological table order
                foreach (array_reverse(array_keys($tables)) as $table) {
                    if (! isset($allowedTables[$table])) {
                        continue;
                    }
                    $conn->table($table)->delete();
                }

                foreach ($tables as $table => $rows) {
                    if (! isset($allowedTables[$table]) || ! is_array($rows) || $rows === []) {
                        continue;
                    }
                    foreach (array_chunk($rows, 200) as $chunk) {
                        $conn->table($table)->insert($chunk);
                        $restoredRows += count($chunk);
                    }
                }

                if ($driver === 'pgsql') {
                    foreach (array_keys($tables) as $table) {
                        if (! isset($allowedTables[$table])) {
                            continue;
                        }
                        try {
                            $conn->statement(
                                "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), COALESCE((SELECT MAX(id) FROM \"{$table}\"), 1), true)"
                            );
                        } catch (Throwable) {
                            // Ignore tables without serial sequence
                        }
                    }
                }
            });
        } finally {
            if ($driver === 'sqlite') {
                $conn->statement('PRAGMA foreign_keys = ON');
            } elseif ($driver === 'mysql') {
                $conn->statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        return $restoredRows;
    }

    public function dropTenantSchema(Business $business): void
    {
        $driver = $this->defaultDriver();
        $schema = $this->schemaName($business);

        $this->db->purge('tenant');
        if ($this->currentBusiness?->id === $business->id) {
            $this->currentBusiness = null;
        }
        if ($this->configuredBusinessId === $business->id) {
            $this->configuredBusinessId = null;
            $this->configuredDriver = null;
            $this->configuredTarget = null;
        }

        if ($driver === 'pgsql') {
            $this->db->connection('pgsql')->statement("DROP SCHEMA IF EXISTS \"{$schema}\" CASCADE");
        } elseif ($driver === 'mysql') {
            $this->db->connection('mysql')->statement("DROP DATABASE IF EXISTS `{$schema}`");
        } else {
            $path = $this->sqlitePath($business);
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        $business->forceFill([
            'tenant_provisioned_at' => null,
        ])->save();
    }

    public function dropAllTenantDatabases(): int
    {
        $driver = $this->defaultDriver();
        $dropped = 0;

        $this->resetState();

        $isTenantName = static fn (string $name): bool => (bool) preg_match(
            '/^(db_[a-z0-9_]+_[a-z0-9]{7}|tenant_\d+)$/',
            $name
        );

        if ($driver === 'mysql') {
            $centralDb = (string) config('database.connections.mysql.database', 'tynbook');
            $rows = $this->db->connection('mysql')->select('SHOW DATABASES');
            foreach ($rows as $row) {
                $dbName = (string) ($row->Database ?? array_values((array) $row)[0] ?? '');
                if ($dbName === '' || $dbName === $centralDb || ! $isTenantName($dbName)) {
                    continue;
                }
                $this->db->connection('mysql')->statement("DROP DATABASE IF EXISTS `{$dbName}`");
                $dropped++;
            }

            return $dropped;
        }

        if ($driver === 'pgsql') {
            $rows = $this->db->connection('pgsql')->select(
                'SELECT nspname FROM pg_namespace WHERE nspname LIKE ? OR nspname LIKE ?',
                ['db_%', 'tenant_%']
            );
            foreach ($rows as $row) {
                $schema = (string) ($row->nspname ?? '');
                if ($schema === '' || ! $isTenantName($schema)) {
                    continue;
                }
                $this->db->connection('pgsql')->statement("DROP SCHEMA IF EXISTS \"{$schema}\" CASCADE");
                $dropped++;
            }

            return $dropped;
        }

        $folder = app()->environment('testing')
            ? self::testingTenantsDir()
            : storage_path('app/tenants');

        if (File::isDirectory($folder)) {
            foreach (File::files($folder) as $file) {
                if ($file->getExtension() === 'sqlite') {
                    @unlink($file->getPathname());
                    $dropped++;
                }
            }
        }

        return $dropped;
    }
}
