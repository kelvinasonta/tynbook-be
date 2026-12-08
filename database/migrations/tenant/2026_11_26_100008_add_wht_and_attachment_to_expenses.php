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
                if (! $schema->hasColumn('expenses', 'wht_kobo')) {
                    $table->bigInteger('wht_kobo')->default(0)->after('tax_kobo');
                }
                if (! $schema->hasColumn('expenses', 'wht_rate_bps')) {
                    $table->integer('wht_rate_bps')->default(0)->after('wht_kobo');
                }
                if (! $schema->hasColumn('expenses', 'attachment_path')) {
                    $table->string('attachment_path', 500)->nullable()->after('reference');
                }
                if (! $schema->hasColumn('expenses', 'attachment_name')) {
                    $table->string('attachment_name', 255)->nullable()->after('attachment_path');
                }
            });
        }

        if ($schema->hasTable('recurring_bills')) {
            $schema->table('recurring_bills', function (Blueprint $table) use ($schema): void {
                if (! $schema->hasColumn('recurring_bills', 'wht_kobo')) {
                    $table->bigInteger('wht_kobo')->default(0)->after('tax_kobo');
                }
                if (! $schema->hasColumn('recurring_bills', 'wht_rate_bps')) {
                    $table->integer('wht_rate_bps')->default(0)->after('wht_kobo');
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
                    ['wht_kobo', 'wht_rate_bps', 'attachment_path', 'attachment_name'],
                    fn (string $col) => $schema->hasColumn('expenses', $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        if ($schema->hasTable('recurring_bills')) {
            $schema->table('recurring_bills', function (Blueprint $table) use ($schema): void {
                $drop = array_values(array_filter(
                    ['wht_kobo', 'wht_rate_bps'],
                    fn (string $col) => $schema->hasColumn('recurring_bills', $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
