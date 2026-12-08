<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    protected $connection = 'tenant';

    /**
     * @var list<string>
     */
    private array $tables = [
        'leads',
        'deals',
        'sales_orders',
        'company_documents',
        'expenses',
        'income_entries',
        'virtual_accounts',
        'bank_transactions',
        'workflow_rules',
        'warehouses',
        'suppliers',
        'inventory_items',
        'purchase_orders',
        'projects',
        'tasks',
        'approval_requests',
        'approval_policies',
        'in_app_notifications',
    ];

    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $conn = DB::connection('tenant');

        foreach ($this->tables as $tableName) {
            if (! $schema->hasTable($tableName)) {
                continue;
            }

            if (! $schema->hasColumn($tableName, 'uuid')) {
                $schema->table($tableName, function (Blueprint $table): void {
                    $table->uuid('uuid')->nullable()->after('id');
                });
            }

            $conn->table($tableName)
                ->whereNull('uuid')
                ->select('id')
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($conn, $tableName): void {
                    foreach ($rows as $row) {
                        $conn->table($tableName)
                            ->where('id', $row->id)
                            ->update(['uuid' => (string) Str::uuid()]);
                    }
                });

            $indexName = "{$tableName}_uuid_unique";
            if (! $schema->hasIndex($tableName, $indexName)) {
                $schema->table($tableName, function (Blueprint $table) use ($indexName): void {
                    $table->unique('uuid', $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        foreach ($this->tables as $tableName) {
            if (! $schema->hasTable($tableName) || ! $schema->hasColumn($tableName, 'uuid')) {
                continue;
            }

            $indexName = "{$tableName}_uuid_unique";
            if ($schema->hasIndex($tableName, $indexName)) {
                $schema->table($tableName, function (Blueprint $table) use ($indexName): void {
                    $table->dropUnique($indexName);
                });
            }

            $schema->table($tableName, function (Blueprint $table): void {
                $table->dropColumn('uuid');
            });
        }
    }
};
