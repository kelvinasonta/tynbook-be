<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            if (! Schema::hasColumn('businesses', 'owner_daily_brief_enabled')) {
                $table->boolean('owner_daily_brief_enabled')->default(false)->after('whatsapp_template_namespace');
            }
            if (! Schema::hasColumn('businesses', 'owner_daily_brief_hour')) {
                $table->unsignedTinyInteger('owner_daily_brief_hour')->default(8)->after('owner_daily_brief_enabled');
            }
            if (! Schema::hasColumn('businesses', 'owner_daily_brief_timezone')) {
                $table->string('owner_daily_brief_timezone', 64)->default('Africa/Lagos')->after('owner_daily_brief_hour');
            }

            $table->index(['owner_daily_brief_enabled', 'owner_daily_brief_hour'], 'businesses_owner_brief_idx');
        });

        Schema::table('chaser_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('chaser_rules', 'fallback_enabled')) {
                $table->boolean('fallback_enabled')->default(true)->after('is_active');
            }
            if (! Schema::hasColumn('chaser_rules', 'fallback_after_hours')) {
                $table->unsignedTinyInteger('fallback_after_hours')->default(4)->after('fallback_enabled');
            }
            if (! Schema::hasColumn('chaser_rules', 'fallback_channel')) {
                $table->string('fallback_channel', 16)->default('sms')->after('fallback_after_hours');
            }
            if (! Schema::hasColumn('chaser_rules', 'bundle_overdue_statements')) {
                $table->boolean('bundle_overdue_statements')->default(true)->after('fallback_channel');
            }
            if (! Schema::hasColumn('chaser_rules', 'use_adaptive_timing')) {
                $table->boolean('use_adaptive_timing')->default(true)->after('bundle_overdue_statements');
            }
        });

        if (! Schema::hasTable('customer_payment_profiles')) {
            Schema::create('customer_payment_profiles', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->unsignedInteger('paid_invoices_count')->default(0);
                $table->decimal('avg_days_to_pay', 6, 2)->nullable();
                $table->decimal('median_days_to_pay', 6, 2)->nullable();
                $table->unsignedSmallInteger('broken_promises_count')->default(0);
                $table->string('payer_tier', 24)->default('steady');
                $table->string('best_channel', 24)->nullable();
                $table->unsignedTinyInteger('best_send_hour')->nullable();
                $table->json('channel_response_stats')->nullable();
                $table->timestamp('last_recalculated_at')->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'customer_id'], 'cust_pay_profiles_unique');
                $table->index(['business_id', 'payer_tier'], 'cust_pay_profiles_tier_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_payment_profiles');

        Schema::table('chaser_rules', function (Blueprint $table): void {
            $table->dropColumn([
                'fallback_enabled',
                'fallback_after_hours',
                'fallback_channel',
                'bundle_overdue_statements',
                'use_adaptive_timing',
            ]);
        });

        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropIndex('businesses_owner_brief_idx');
            $table->dropColumn([
                'owner_daily_brief_enabled',
                'owner_daily_brief_hour',
                'owner_daily_brief_timezone',
            ]);
        });
    }
};
