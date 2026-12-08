<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_notifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('type', 64);
            $table->string('title', 160);
            $table->text('body');
            $table->string('severity', 24)->default('info');
            $table->string('action_url', 255)->nullable();
            $table->string('entity_type', 64)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'read_at', 'created_at'], 'tenant_notif_user_read_idx');
            $table->index(['type', 'created_at'], 'tenant_notif_type_idx');
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('expense_number', 40)->unique();
            $table->string('title', 180);
            $table->string('category', 80);
            $table->string('vendor_name', 160)->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('amount_kobo');
            $table->unsignedBigInteger('tax_kobo')->default(0);
            $table->date('expense_date');
            $table->string('payment_method', 32)->default('bank_transfer');
            $table->string('reference', 120)->nullable();
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'expense_date'], 'tenant_exp_status_date_idx');
            $table->index(['category'], 'tenant_exp_category_idx');
        });

        Schema::create('income_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 64)->unique();
            $table->string('title', 180);
            $table->string('source', 80)->default('sales');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('amount_kobo');
            $table->date('received_date');
            $table->string('payment_method', 32)->default('bank_transfer');
            $table->string('status', 24)->default('recorded');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['received_date', 'source'], 'tenant_income_date_src_idx');
        });

        Schema::create('virtual_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('account_name', 160);
            $table->string('account_number', 32)->unique();
            $table->string('bank_name', 120);
            $table->string('provider', 48)->default('paystack_titan');
            $table->string('provider_reference', 120)->nullable();
            $table->string('currency', 8)->default('NGN');
            $table->string('status', 24)->default('active');
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status'], 'tenant_va_customer_idx');
        });

        Schema::create('bank_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('external_ref', 120)->nullable();
            $table->date('transaction_date');
            $table->string('direction', 16);
            $table->unsignedBigInteger('amount_kobo');
            $table->string('description', 255);
            $table->string('counterparty_name', 160)->nullable();
            $table->string('reconciled_type', 48)->nullable();
            $table->unsignedBigInteger('reconciled_id')->nullable();
            $table->string('status', 24)->default('unreconciled');
            $table->timestamp('reconciled_at')->nullable();
            $table->unsignedBigInteger('reconciled_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'transaction_date'], 'tenant_bank_tx_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('virtual_accounts');
        Schema::dropIfExists('income_entries');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('in_app_notifications');
    }
};
