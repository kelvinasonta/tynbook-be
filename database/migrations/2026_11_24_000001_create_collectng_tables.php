<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->nullable()->unique();
            $table->string('rc_number')->nullable();
            $table->string('tin')->nullable();
            $table->string('tax_office', 120)->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('brand_color', 16)->default('#1B212D');
            $table->string('accent_color', 16)->default('#C8EE44');
            $table->string('tagline', 160)->nullable();
            $table->string('website')->nullable();
            $table->string('bank_name')->nullable();
            $table->string('account_number', 20)->nullable();
            $table->string('account_name')->nullable();
            $table->string('paystack_payment_link')->nullable();
            $table->text('paystack_secret_key')->nullable();
            $table->string('paystack_customer_code')->nullable();
            $table->string('paystack_subscription_code')->nullable();
            $table->text('paystack_email_token')->nullable();
            $table->decimal('default_vat_rate', 5, 2)->default(7.50);
            $table->boolean('vat_registered')->default(true);
            $table->decimal('default_wht_rate', 5, 2)->default(0.00);
            $table->boolean('wht_agent')->default(true);
            $table->string('invoice_prefix', 16)->default('INV');
            $table->string('currency', 8)->default('NGN');
            $table->string('credit_limit_mode', 24)->default('block');
            $table->string('einvoice_mode', 24)->default('readiness');
            $table->string('einvoice_provider', 64)->nullable();
            $table->string('einvoice_endpoint_url')->nullable();
            $table->string('einvoice_client_id', 160)->nullable();
            $table->text('einvoice_api_secret')->nullable();
            $table->text('whatsapp_token')->nullable();
            $table->string('whatsapp_phone_number_id', 64)->nullable();
            $table->string('whatsapp_api_version', 16)->default('v20.0');
            $table->string('whatsapp_template_namespace')->nullable();
            $table->text('termii_api_key')->nullable();
            $table->string('termii_sender_id', 32)->nullable();
            $table->string('termii_channel', 32)->default('generic');
            $table->json('notification_preferences')->nullable();
            $table->boolean('early_discount_enabled')->default(false);
            $table->decimal('early_discount_rate', 5, 2)->default(0.00);
            $table->unsignedSmallInteger('early_discount_days')->default(5);
            $table->boolean('late_fee_enabled')->default(false);
            $table->string('late_fee_type', 16)->default('percent');
            $table->decimal('late_fee_value', 8, 2)->default(0.00);
            $table->unsignedBigInteger('late_fee_fixed_kobo')->default(0);
            $table->unsignedSmallInteger('late_fee_grace_days')->default(3);
            $table->unsignedBigInteger('late_fee_max_kobo')->nullable();
            $table->string('plan', 32)->default('starter');
            $table->string('subscription_status', 32)->default('active');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('plan_started_at')->nullable();
            $table->timestamp('plan_renews_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('pending_downgrade_plan', 32)->nullable();
            $table->unsignedSmallInteger('failed_payment_attempts')->default(0);
            $table->string('status', 24)->default('active');
            $table->string('industry', 80)->nullable();
            $table->string('tenant_schema', 80)->nullable();
            $table->timestamp('tenant_provisioned_at')->nullable();
            $table->json('enabled_modules')->nullable();
            $table->timestamp('onboarding_completed_at')->nullable();
            $table->timestamp('onboarding_dismissed_at')->nullable();
            $table->unsignedTinyInteger('onboarding_step')->default(1);
            $table->json('onboarding_state')->nullable();
            $table->unsignedInteger('audit_retention_days')->default(2555);
            $table->timestamp('closure_requested_at')->nullable();
            $table->timestamp('closure_scheduled_for')->nullable();
            $table->string('closure_reason', 500)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreign('active_business_id')
                ->references('id')
                ->on('businesses')
                ->nullOnDelete();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80);
            $table->string('description', 255)->nullable();
            $table->json('permissions');
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['business_id', 'slug']);
        });

        Schema::create('business_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 32)->default('owner');
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('status', 24)->default('active');
            $table->json('permission_overrides')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'user_id']);
        });

        Schema::create('team_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('role', 80)->default('staff');
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('token', 80)->unique();
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'email', 'status']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'action']);
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('public_document_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 32);
            $table->unsignedBigInteger('document_id');
            $table->string('token', 80)->unique();
            $table->timestamps();

            $table->index(['business_id', 'document_type', 'document_id'], 'public_doc_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_document_tokens');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('team_invitations');
        Schema::dropIfExists('business_user');
        Schema::dropIfExists('roles');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['active_business_id']);
        });

        Schema::dropIfExists('businesses');
    }
};
