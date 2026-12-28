<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->boolean('is_optional')->default(false)->after('vat_rate');
            $table->boolean('is_selected')->default(true)->after('is_optional');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('accepted_signature_name', 160)->nullable()->after('approved_at');
            $table->string('accepted_signature_title', 160)->nullable()->after('accepted_signature_name');
            $table->string('accepted_ip', 45)->nullable()->after('accepted_signature_title');
            $table->timestamp('accepted_at')->nullable()->after('accepted_ip');
            $table->string('counter_offer_notes', 1000)->nullable()->after('accepted_at');
            $table->string('counter_offer_status', 24)->nullable()->after('counter_offer_notes');
            $table->timestamp('counter_offer_at')->nullable()->after('counter_offer_status');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropColumn(['is_optional', 'is_selected']);
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn([
                'accepted_signature_name',
                'accepted_signature_title',
                'accepted_ip',
                'accepted_at',
                'counter_offer_notes',
                'counter_offer_status',
                'counter_offer_at',
            ]);
        });
    }
};
