<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'paystack_email_token')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('paystack_email_token')->nullable()->after('paystack_customer_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'paystack_email_token')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('paystack_email_token');
            });
        }
    }
};
