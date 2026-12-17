<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            if (! Schema::hasColumn('customers', 'bank_account_number')) {
                $table->string('bank_account_number', 24)->nullable()->after('tin')->index();
            }
            if (! Schema::hasColumn('customers', 'bank_name')) {
                $table->string('bank_name', 120)->nullable()->after('bank_account_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            foreach (['bank_account_number', 'bank_name'] as $col) {
                if (Schema::hasColumn('customers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
