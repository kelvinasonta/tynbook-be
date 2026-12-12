<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        if (! Schema::hasColumn('audit_logs', 'uuid')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('uuid', 36)->nullable()->after('id');
            });
        }

        $rows = DB::table('audit_logs')->whereNull('uuid')->select('id')->get();
        foreach ($rows as $row) {
            DB::table('audit_logs')
                ->where('id', $row->id)
                ->update(['uuid' => (string) Str::ulid()]);
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->unique('uuid', 'audit_logs_uuid_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_logs') || ! Schema::hasColumn('audit_logs', 'uuid')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropUnique('audit_logs_uuid_unique');
            $table->dropColumn('uuid');
        });
    }
};
