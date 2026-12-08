<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $tables = [
        'customers',
        'invoices',
        'payments',
        'receipts',
        'recurring_invoices',
        'catalog_items',
        'document_templates',
        'chaser_rules',
        'chaser_logs',
        'support_tickets',
        'roles',
        'team_invitations',
        'tenant_backups',
        'subscription_payments',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'uuid')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->uuid('uuid')->nullable()->after('id');
                });
            }

            $rows = DB::table($tableName)->whereNull('uuid')->select('id')->get();
            foreach ($rows as $row) {
                DB::table($tableName)
                    ->where('id', $row->id)
                    ->update(['uuid' => (string) Str::uuid()]);
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $indexName = "{$tableName}_uuid_unique";
                if (! Schema::hasIndex($tableName, $indexName)) {
                    $table->unique('uuid', $indexName);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'uuid')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $indexName = "{$tableName}_uuid_unique";
                if (Schema::hasIndex($tableName, $indexName)) {
                    $table->dropUnique($indexName);
                }
                $table->dropColumn('uuid');
            });
        }
    }
};
