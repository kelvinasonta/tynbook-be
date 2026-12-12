<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_invitations')) {
            Schema::table('team_invitations', function (Blueprint $table): void {
                if (! Schema::hasColumn('team_invitations', 'first_name')) {
                    $table->string('first_name', 120)->nullable()->after('invited_by');
                }
                if (! Schema::hasColumn('team_invitations', 'last_name')) {
                    $table->string('last_name', 120)->nullable()->after('first_name');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('team_invitations')) {
            Schema::table('team_invitations', function (Blueprint $table): void {
                $drop = array_values(array_filter(
                    ['first_name', 'last_name'],
                    fn (string $col) => Schema::hasColumn('team_invitations', $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
