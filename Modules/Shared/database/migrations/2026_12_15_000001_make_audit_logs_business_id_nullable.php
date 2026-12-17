<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropForeign(['business_id']);
        });

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('business_id')->nullable()->change();
            $table->foreign('business_id')
                ->references('id')
                ->on('businesses')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropForeign(['business_id']);
        });

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('business_id')->nullable(false)->change();
            $table->foreign('business_id')
                ->references('id')
                ->on('businesses')
                ->cascadeOnDelete();
        });
    }
};
