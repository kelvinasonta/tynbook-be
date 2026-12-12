<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('plan', 30)->default('starter')->after('active_business_id');
            $table->string('subscription_status', 30)->default('active')->after('plan');
            $table->timestamp('plan_started_at')->nullable()->after('subscription_status');
            $table->timestamp('plan_renews_at')->nullable()->after('plan_started_at');
            $table->timestamp('grace_ends_at')->nullable()->after('plan_renews_at');
            $table->timestamp('cancelled_at')->nullable()->after('grace_ends_at');
            $table->string('pending_downgrade_plan', 30)->nullable()->after('cancelled_at');
            $table->string('paystack_subscription_code')->nullable()->after('pending_downgrade_plan');
            $table->string('paystack_customer_code')->nullable()->after('paystack_subscription_code');
            $table->unsignedInteger('failed_payment_attempts')->default(0)->after('paystack_customer_code');
        });

        // Backfill owner subscription from their highest-ranked owned business
        $rank = ['starter' => 0, 'growth' => 1, 'business' => 1, 'enterprise' => 2];
        $users = DB::table('users')->select('id')->get();
        foreach ($users as $user) {
            $businesses = DB::table('businesses')
                ->where('owner_id', $user->id)
                ->orderBy('id')
                ->get();
            if ($businesses->isEmpty()) {
                continue;
            }
            $best = $businesses->sortByDesc(fn ($b) => $rank[$b->plan ?? 'starter'] ?? 0)->first();
            if ($best) {
                $normalizedPlan = ($best->plan ?? 'starter') === 'growth' ? 'business' : ($best->plan ?? 'starter');
                DB::table('users')->where('id', $user->id)->update([
                    'plan' => $normalizedPlan,
                    'subscription_status' => $best->subscription_status ?? 'active',
                    'plan_started_at' => $best->plan_started_at,
                    'plan_renews_at' => $best->plan_renews_at,
                    'grace_ends_at' => $best->grace_ends_at,
                    'cancelled_at' => $best->cancelled_at,
                    'pending_downgrade_plan' => $best->pending_downgrade_plan,
                    'paystack_subscription_code' => $best->paystack_subscription_code,
                    'paystack_customer_code' => $best->paystack_customer_code,
                    'failed_payment_attempts' => $best->failed_payment_attempts ?? 0,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'plan',
                'subscription_status',
                'plan_started_at',
                'plan_renews_at',
                'grace_ends_at',
                'cancelled_at',
                'pending_downgrade_plan',
                'paystack_subscription_code',
                'paystack_customer_code',
                'failed_payment_attempts',
            ]);
        });
    }
};
