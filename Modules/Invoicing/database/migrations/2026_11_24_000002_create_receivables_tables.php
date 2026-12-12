<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('customer_type', 24)->default('business');
            $table->string('name');
            $table->string('company_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32);
            $table->string('work_phone', 32)->nullable();
            $table->string('currency', 8)->default('NGN');
            $table->string('tin')->nullable();
            $table->string('website')->nullable();
            $table->string('department', 120)->nullable();
            $table->string('designation', 120)->nullable();
            $table->text('address')->nullable();
            $table->unsignedBigInteger('credit_limit_kobo')->default(0);
            $table->string('credit_limit_mode', 24)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(14);
            $table->boolean('portal_enabled')->default(true);
            $table->json('communication_preferences')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_id', 'name']);
        });

        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24)->default('service');
            $table->string('name');
            $table->string('sku', 64)->nullable();
            $table->string('description', 255)->nullable();
            $table->string('unit', 32)->default('unit');
            $table->unsignedBigInteger('unit_price_kobo')->default(0);
            $table->decimal('default_tax_rate', 5, 2)->nullable();
            $table->string('tax_treatment', 24)->default('taxable');
            $table->string('hsn_sac_code', 32)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_id', 'is_active', 'name']);
        });

        Schema::create('document_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 40);
            $table->string('style', 32)->default('modern');
            $table->boolean('is_default')->default(false);
            $table->string('primary_color', 16)->default('#1B212D');
            $table->string('accent_color', 16)->default('#C8EE44');
            $table->boolean('show_logo')->default(true);
            $table->boolean('show_business_details')->default(true);
            $table->boolean('show_tax_breakdown')->default(true);
            $table->boolean('show_payment_instructions')->default(true);
            $table->boolean('show_signature')->default(false);
            $table->string('custom_business_name')->nullable();
            $table->text('custom_address')->nullable();
            $table->string('custom_contact')->nullable();
            $table->string('header_text', 255)->nullable();
            $table->text('payment_instructions')->nullable();
            $table->text('footer_text')->nullable();
            $table->string('signature_name', 120)->nullable();
            $table->string('signature_title', 120)->nullable();
            $table->string('email_subject', 255)->nullable();
            $table->text('body_template')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_id', 'type', 'is_default']);
        });

        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('frequency', 24);
            $table->unsignedInteger('custom_interval_days')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_billing_date');
            $table->timestamp('last_billed_at')->nullable();
            $table->unsignedSmallInteger('due_days')->default(14);
            $table->string('status', 24)->default('active');
            $table->boolean('auto_send_email')->default(true);
            $table->boolean('send_reminders')->default(true);
            $table->decimal('vat_rate', 5, 2)->default(7.50);
            $table->decimal('wht_rate', 5, 2)->default(0.00);
            $table->string('wht_category', 64)->nullable();
            $table->string('discount_type', 24)->default('none');
            $table->decimal('discount_value', 10, 2)->default(0.00);
            $table->unsignedBigInteger('discount_fixed_kobo')->default(0);
            $table->boolean('early_discount_enabled')->default(false);
            $table->decimal('early_discount_rate', 5, 2)->default(0.00);
            $table->unsignedSmallInteger('early_discount_days')->default(0);
            $table->boolean('late_fee_enabled')->default(false);
            $table->string('late_fee_type', 16)->default('percent');
            $table->decimal('late_fee_value', 8, 2)->default(0.00);
            $table->unsignedBigInteger('late_fee_fixed_kobo')->default(0);
            $table->unsignedSmallInteger('late_fee_grace_days')->default(0);
            $table->unsignedBigInteger('late_fee_max_kobo')->nullable();
            $table->json('items');
            $table->text('notes')->nullable();
            $table->text('payment_instructions')->nullable();
            $table->unsignedInteger('generated_count')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status', 'next_billing_date'], 'recurring_schedule_due_idx');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            $table->foreignId('recurring_invoice_id')->nullable()->constrained('recurring_invoices')->nullOnDelete();
            $table->string('billing_period_key', 32)->nullable();
            $table->string('document_type', 24)->default('invoice');
            $table->string('invoice_number', 64);
            $table->string('public_token', 64)->unique();
            $table->date('issue_date');
            $table->date('due_date');
            $table->unsignedBigInteger('subtotal_kobo');
            $table->string('discount_type', 24)->default('none');
            $table->decimal('discount_value', 10, 2)->default(0);
            $table->unsignedBigInteger('discount_kobo')->default(0);
            $table->unsignedBigInteger('taxable_subtotal_kobo')->default(0);
            $table->unsignedBigInteger('non_taxable_subtotal_kobo')->default(0);
            $table->unsignedBigInteger('zero_rated_subtotal_kobo')->default(0);
            $table->unsignedBigInteger('exempt_subtotal_kobo')->default(0);
            $table->decimal('vat_rate', 5, 2)->default(0.00);
            $table->unsignedBigInteger('vat_kobo')->default(0);
            $table->decimal('wht_rate', 5, 2)->default(0.00);
            $table->unsignedBigInteger('wht_kobo')->default(0);
            $table->string('wht_category', 64)->nullable();
            $table->unsignedBigInteger('total_kobo');
            $table->unsignedBigInteger('net_payable_kobo');
            $table->unsignedBigInteger('paid_kobo')->default(0);
            $table->string('status', 32)->default('draft');
            $table->string('lpo_number', 64)->nullable();
            $table->string('internal_approval_ref', 64)->nullable();
            $table->text('payment_instructions')->nullable();
            $table->string('approval_status', 24)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejected_reason', 500)->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('source_quote_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('converted_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->boolean('credit_limit_exceeded')->default(false);
            $table->unsignedBigInteger('credit_exposure_at_creation_kobo')->nullable();
            $table->unsignedBigInteger('credit_limit_at_creation_kobo')->nullable();
            $table->boolean('credit_override_used')->default(false);
            $table->foreignId('credit_override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('credit_override_at')->nullable();
            $table->string('credit_override_reason', 255)->nullable();
            $table->string('credit_approval_status', 32)->nullable();
            $table->foreignId('credit_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('credit_approved_at')->nullable();
            $table->string('credit_rejected_reason', 255)->nullable();
            $table->string('einvoice_status', 32)->default('not_submitted');
            $table->string('einvoice_irn', 120)->nullable();
            $table->string('einvoice_csid', 120)->nullable();
            $table->timestamp('einvoice_submitted_at')->nullable();
            $table->json('einvoice_payload')->nullable();
            $table->string('einvoice_last_error', 500)->nullable();
            $table->boolean('is_disputed')->default(false);
            $table->string('dispute_reason')->nullable();
            $table->string('wht_credit_note_number', 64)->nullable();
            $table->timestamp('wht_credit_note_received_at')->nullable();
            $table->boolean('early_discount_enabled')->default(false);
            $table->decimal('early_discount_rate', 5, 2)->default(0.00);
            $table->unsignedSmallInteger('early_discount_days')->default(0);
            $table->date('early_discount_deadline')->nullable();
            $table->unsignedBigInteger('early_discount_kobo')->default(0);
            $table->timestamp('early_discount_applied_at')->nullable();
            $table->boolean('late_fee_enabled')->default(false);
            $table->string('late_fee_type', 16)->default('percent');
            $table->decimal('late_fee_value', 8, 2)->default(0.00);
            $table->unsignedBigInteger('late_fee_fixed_kobo')->default(0);
            $table->unsignedSmallInteger('late_fee_grace_days')->default(0);
            $table->unsignedBigInteger('late_fee_max_kobo')->nullable();
            $table->unsignedBigInteger('late_fee_kobo')->default(0);
            $table->timestamp('late_fee_applied_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'invoice_number']);
            $table->unique(['recurring_invoice_id', 'billing_period_key'], 'invoices_recurring_period_unique');
            $table->index(['business_id', 'status', 'due_date']);
            $table->index(['business_id', 'document_type', 'approval_status']);
            $table->index(['business_id', 'customer_id', 'document_type', 'status'], 'inv_credit_exposure_idx');
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catalog_item_id')->nullable()->constrained('catalog_items')->nullOnDelete();
            $table->string('description');
            $table->decimal('quantity', 10, 2)->default(1);
            $table->unsignedBigInteger('unit_price_kobo');
            $table->unsignedBigInteger('discount_kobo')->default(0);
            $table->unsignedBigInteger('line_total_kobo');
            $table->string('tax_treatment', 24)->default('taxable');
            $table->string('hsn_sac_code', 32)->nullable();
            $table->unsignedBigInteger('vat_kobo')->default(0);
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_kobo');
            $table->string('method', 32)->default('bank_transfer');
            $table->string('status', 32)->default('confirmed');
            $table->string('reference', 120)->nullable();
            $table->string('payer_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['invoice_id', 'status']);
            $table->unique(['business_id', 'reference'], 'payments_business_reference_unique');
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            $table->string('receipt_number', 64);
            $table->string('public_token', 64)->unique();
            $table->unsignedBigInteger('amount_paid_kobo');
            $table->unsignedBigInteger('invoice_total_kobo');
            $table->unsignedBigInteger('invoice_paid_to_date_kobo');
            $table->unsignedBigInteger('outstanding_balance_kobo');
            $table->string('payment_method', 32);
            $table->string('payment_reference', 120)->nullable();
            $table->string('payer_name')->nullable();
            $table->timestamp('paid_at');
            $table->timestamp('issued_at');
            $table->timestamp('email_sent_at')->nullable();
            $table->timestamp('whatsapp_sent_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'receipt_number']);
            $table->index(['business_id', 'invoice_id']);
            $table->index(['business_id', 'issued_at']);
        });

        Schema::create('chaser_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('event_type', 48)->default('payment_reminder');
            $table->integer('trigger_days_offset');
            $table->string('channel', 24)->default('whatsapp');
            $table->text('template_body');
            $table->string('whatsapp_template_name', 120)->nullable();
            $table->string('whatsapp_template_language', 16)->default('en');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['business_id', 'is_active']);
        });

        Schema::create('chaser_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('receipt_id')->nullable()->constrained('receipts')->nullOnDelete();
            $table->foreignId('chaser_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type', 48)->default('payment_reminder');
            $table->string('channel', 24);
            $table->string('recipient');
            $table->string('idempotency_key', 120)->nullable();
            $table->text('message_preview');
            $table->string('status', 24)->default('sent');
            $table->string('provider', 40)->nullable();
            $table->string('provider_message_id', 160)->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->index(['invoice_id', 'chaser_rule_id']);
            $table->index(['business_id', 'customer_id', 'created_at'], 'chaser_logs_customer_history_idx');
            $table->unique(['business_id', 'idempotency_key'], 'chaser_logs_business_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chaser_logs');
        Schema::dropIfExists('chaser_rules');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('recurring_invoices');
        Schema::dropIfExists('document_templates');
        Schema::dropIfExists('catalog_items');
        Schema::dropIfExists('customers');
    }
};
