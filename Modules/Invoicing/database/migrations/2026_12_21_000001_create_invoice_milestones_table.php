<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_milestones', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(1);
            $table->string('title', 160);
            $table->decimal('percentage', 5, 2)->nullable();
            $table->unsignedBigInteger('amount_kobo');
            $table->unsignedBigInteger('paid_kobo')->default(0);
            $table->date('due_date')->nullable();
            $table->string('status', 24)->default('pending'); // pending, partial, paid, overdue
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'invoice_id', 'sort_order']);
            $table->index(['business_id', 'status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_milestones');
    }
};
