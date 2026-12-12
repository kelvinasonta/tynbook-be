<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('businesses', 'invoice_preferences')) {
            Schema::table('businesses', function (Blueprint $table): void {
                $table->json('invoice_preferences')->nullable()->after('notification_preferences');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('businesses', 'invoice_preferences')) {
            Schema::table('businesses', function (Blueprint $table): void {
                $table->dropColumn('invoice_preferences');
            });
        }
    }
};
