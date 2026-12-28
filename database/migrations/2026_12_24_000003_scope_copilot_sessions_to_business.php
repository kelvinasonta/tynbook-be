<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('copilot_sessions')) {
            return;
        }

        Schema::table('copilot_sessions', function (Blueprint $table): void {
            $table->dropUnique('copilot_sessions_actor_unique');
            $table->unique(
                ['channel', 'channel_identifier', 'actor_type', 'business_id'],
                'copilot_sessions_actor_biz_unique'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('copilot_sessions')) {
            return;
        }

        Schema::table('copilot_sessions', function (Blueprint $table): void {
            $table->dropUnique('copilot_sessions_actor_biz_unique');
            $table->unique(
                ['channel', 'channel_identifier', 'actor_type'],
                'copilot_sessions_actor_unique'
            );
        });
    }
};
