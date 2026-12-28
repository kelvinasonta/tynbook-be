<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('credit_note_total_kobo')->default(0)->after('paid_kobo');
        });

        Schema::create('credit_notes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('credit_note_number', 64);
            $table->string('reason', 500);
            $table->unsignedBigInteger('subtotal_kobo')->default(0);
            $table->unsignedBigInteger('vat_kobo')->default(0);
            $table->unsignedBigInteger('wht_kobo')->default(0);
            $table->unsignedBigInteger('total_kobo');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->unique(['business_id', 'credit_note_number']);
            $table->index(['business_id', 'invoice_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_notes');

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('credit_note_total_kobo');
        });
    }
};
