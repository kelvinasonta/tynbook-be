<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            if (! Schema::hasColumn('businesses', 'preferred_payment_gateway')) {
                $table->string('preferred_payment_gateway', 32)->default('paystack')->after('paystack_payment_link');
            }
            if (! Schema::hasColumn('businesses', 'paystack_public_key')) {
                $table->string('paystack_public_key', 255)->nullable()->after('preferred_payment_gateway');
            }
            if (! Schema::hasColumn('businesses', 'bachs_secret_key')) {
                $table->text('bachs_secret_key')->nullable()->after('paystack_secret_key');
            }
            if (! Schema::hasColumn('businesses', 'bachs_webhook_secret')) {
                $table->text('bachs_webhook_secret')->nullable()->after('bachs_secret_key');
            }
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            foreach (['preferred_payment_gateway', 'paystack_public_key', 'bachs_secret_key', 'bachs_webhook_secret'] as $col) {
                if (Schema::hasColumn('businesses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
