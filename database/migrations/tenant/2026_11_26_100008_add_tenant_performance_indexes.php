<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('expenses') && $schema->hasColumn('expenses', 'entry_type')) {
            $columns = ['entry_type', 'status', 'expense_date'];
            $indexName = 'tenant_exp_type_status_date_idx';

            if (! $schema->hasIndex('expenses', $indexName) && ! $schema->hasIndex('expenses', $columns)) {
                $schema->table('expenses', function (Blueprint $table) use ($columns, $indexName): void {
                    $table->index($columns, $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('expenses') && $schema->hasIndex('expenses', 'tenant_exp_type_status_date_idx')) {
            $schema->table('expenses', function (Blueprint $table): void {
                $table->dropIndex('tenant_exp_type_status_date_idx');
            });
        }
    }
};
