<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('approval_policies')) {
            Schema::table('approval_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('approval_policies', 'solo_fallback_enabled')) {
                    $table->boolean('solo_fallback_enabled')->default(true)->after('require_maker_checker');
                }
                if (! Schema::hasColumn('approval_policies', 'min_approvers_for_dual_control')) {
                    $table->unsignedSmallInteger('min_approvers_for_dual_control')->default(2)->after('solo_fallback_enabled');
                }
            });
        }

        if (Schema::hasTable('approval_steps')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                if (! Schema::hasColumn('approval_steps', 'required_role_slugs')) {
                    $table->json('required_role_slugs')->nullable()->after('required_role_slug');
                }
                if (! Schema::hasColumn('approval_steps', 'required_permission')) {
                    $table->string('required_permission', 80)->nullable()->after('required_role_slugs');
                }
                if (! Schema::hasColumn('approval_steps', 'solo_fallback_used')) {
                    $table->boolean('solo_fallback_used')->default(false)->after('acted_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('approval_steps')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                foreach (['required_role_slugs', 'required_permission', 'solo_fallback_used'] as $col) {
                    if (Schema::hasColumn('approval_steps', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('approval_policies')) {
            Schema::table('approval_policies', function (Blueprint $table): void {
                foreach (['solo_fallback_enabled', 'min_approvers_for_dual_control'] as $col) {
                    if (Schema::hasColumn('approval_policies', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
