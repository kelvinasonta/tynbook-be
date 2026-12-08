<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('expenses')) {
            $schema->table('expenses', function (Blueprint $table) use ($schema): void {
                if (! $schema->hasColumn('expenses', 'customer_id')) {
                    $table->unsignedBigInteger('customer_id')->nullable()->after('supplier_id')->index();
                }
                if (! $schema->hasColumn('expenses', 'is_billable')) {
                    $table->boolean('is_billable')->default(false)->after('customer_id');
                }
                if (! $schema->hasColumn('expenses', 'billed_invoice_id')) {
                    $table->unsignedBigInteger('billed_invoice_id')->nullable()->after('is_billable');
                }
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('expenses')) {
            $schema->table('expenses', function (Blueprint $table) use ($schema): void {
                $drop = array_values(array_filter(
                    ['customer_id', 'is_billable', 'billed_invoice_id'],
                    fn (string $col) => $schema->hasColumn('expenses', $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
