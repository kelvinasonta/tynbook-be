<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedInteger('view_count')->default(0)->after('public_token');
            $table->timestamp('last_viewed_at')->nullable()->after('view_count');
        });

        Schema::create('invoice_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('ip_hash', 64);
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('viewed_at');

            $table->index(['invoice_id', 'ip_hash', 'viewed_at']);
            $table->index(['business_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_views');

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['view_count', 'last_viewed_at']);
        });
    }
};
