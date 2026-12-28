<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class SubscriptionProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function createOwnerWithTwoWorkspaces(): array
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'plan' => 'starter']);
        $roles = app(RoleService::class);

        $biz1 = Business::create([
            'name' => 'Primary Org',
            'email' => 'ops1@zest.ng',
            'owner_id' => $user->id,
            'status' => 'active',
            'plan' => 'starter',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($biz1);
        $roles->ensureDefaultRoles($biz1);
        $r1 = $roles->resolveRole($biz1, 'owner');
        $biz1->users()->attach($user->id, ['role' => 'owner', 'role_id' => $r1?->id, 'status' => 'active']);

        $biz2 = Business::create([
            'name' => 'Secondary Org',
            'email' => 'ops2@zest.ng',
            'owner_id' => $user->id,
            'status' => 'plan_locked',
            'plan' => 'starter',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($biz2);
        $roles->ensureDefaultRoles($biz2);
        $r2 = $roles->resolveRole($biz2, 'owner');
        $biz2->users()->attach($user->id, ['role' => 'owner', 'role_id' => $r2?->id, 'status' => 'active']);

        return [$user, $biz1, $biz2];
    }

    public function test_verified_enterprise_payment_unlocks_owner_workspaces_and_expiration_enforcer_downgrades(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_123456',
            'services.paystack.public_key' => 'pk_test_123456',
        ]);

        [$user, $biz1, $biz2] = $this->createOwnerWithTwoWorkspaces();
        Sanctum::actingAs($user);

        $subPayment = SubscriptionPayment::create([
            'business_id' => $biz1->id,
            'user_id' => $user->id,
            'plan' => 'enterprise',
            'billing_period' => 'monthly',
            'amount_kobo' => 4500000,
            'reference' => 'CNG-SUB-TEST-ENT01',
            'provider' => 'paystack',
            'status' => SubscriptionPayment::STATUS_PENDING,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 4500000,
                    'currency' => 'NGN',
                    'reference' => 'CNG-SUB-TEST-ENT01',
                ],
            ], 200),
        ]);

        // 1. Verify payment -> upgrades biz1 & unlocks plan_locked biz2
        $verifyRes = $this->withHeader('X-Organization-Id', $biz1->uuid)
            ->postJson('/api/billing/verify', ['reference' => 'CNG-SUB-TEST-ENT01'])
            ->assertOk();
        $verifyRes->assertJsonPath('status', 'confirmed');
        $this->assertSame('enterprise', $biz1->fresh()->plan);
        $this->assertSame('active', $biz2->fresh()->status);

        // 2. Simulate cancelled Enterprise subscription whose billing period has elapsed
        $biz1->update([
            'subscription_status' => 'cancelled',
            'pending_downgrade_plan' => 'starter',
            'plan_renews_at' => now()->subHour(),
        ]);
        $user->update(['plan_renews_at' => now()->subHour()]);

        $this->artisan('tynbook:enforce-subscription-expirations')->assertExitCode(0);

        $this->assertSame('starter', $biz1->fresh()->plan);
        $this->assertSame('plan_locked', $biz2->fresh()->status);
    }

    public function test_sandbox_checkout_is_blocked_in_production_when_gateways_are_unconfigured(): void
    {
        config([
            'services.paystack.secret_key' => null,
            'services.flutterwave.secret_key' => null,
            'billing.allow_sandbox' => false,
        ]);

        [$user, $biz1] = $this->createOwnerWithTwoWorkspaces();
        Sanctum::actingAs($user);

        app()->detectEnvironment(fn () => 'production');

        try {
            $this->withHeader('X-Organization-Id', $biz1->uuid)
                ->postJson('/api/billing/checkout', [
                    'plan' => 'business',
                    'billing_cycle' => 'monthly',
                ])
                ->assertStatus(503);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_cancelled_subscription_before_expiration_reactivates_without_charging(): void
    {
        config(['services.paystack.secret_key' => 'sk_test_mock']);
        \Illuminate\Support\Facades\Http::fake();

        [$user, $biz1] = $this->createOwnerWithTwoWorkspaces();
        $renewsAt = now()->addDay();

        app(\Modules\Subscription\Services\EntitlementService::class)->applyOwnerSubscriptionState($user, [
            'plan' => 'business',
            'subscription_status' => 'cancelled',
            'cancelled_at' => now(),
            'plan_renews_at' => $renewsAt,
        ], $biz1);

        Sanctum::actingAs($user);

        $res = $this->withHeader('X-Organization-Id', $biz1->uuid)
            ->postJson('/api/billing/checkout', [
                'plan' => 'business',
                'billing_cycle' => 'monthly',
            ])
            ->assertOk();

        $res->assertJsonPath('mode', 'reactivated')
            ->assertJsonPath('business.plan', 'business')
            ->assertJsonPath('usage.subscription_status', 'active');

        $this->assertDatabaseCount('subscription_payments', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertNull($user->fresh()->cancelled_at);
    }

    public function test_unrenewed_subscription_gets_seven_day_grace_period_before_starter_downgrade(): void
    {
        [$user, $biz1] = $this->createOwnerWithTwoWorkspaces();
        $lapsedAt = now()->subHour();

        app(\Modules\Subscription\Services\EntitlementService::class)->applyOwnerSubscriptionState($user, [
            'plan' => 'business',
            'subscription_status' => 'active',
            'plan_renews_at' => $lapsedAt,
        ], $biz1);

        $this->artisan('tynbook:enforce-subscription-expirations')->assertExitCode(0);

        $biz1->refresh();
        $user->refresh();
        $this->assertSame('business', $biz1->plan);
        $this->assertSame('grace_period', $user->subscription_status);
        $this->assertNotNull($user->grace_ends_at);
        $this->assertTrue($user->grace_ends_at->between($lapsedAt->copy()->addDays(6)->addHours(23), $lapsedAt->copy()->addDays(7)->addMinute()));

        // After 7-day grace window passes, enforcer downgrades to starter
        $expiredGrace = now()->subMinute();
        $user->forceFill(['grace_ends_at' => $expiredGrace])->save();
        $biz1->forceFill(['grace_ends_at' => $expiredGrace])->save();

        $this->artisan('tynbook:enforce-subscription-expirations')->assertExitCode(0);

        $this->assertSame('starter', $biz1->fresh()->plan);
        $this->assertSame('starter', $user->fresh()->plan);
    }

    public function test_active_monthly_subscriber_can_switch_to_annual_and_extend_renewal_date(): void
    {
        config(['services.paystack.secret_key' => 'sk_test_mock']);
        \Illuminate\Support\Facades\Http::fake([
            'https://api.paystack.co/transaction/initialize' => \Illuminate\Support\Facades\Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/annual_switch_123',
                    'reference' => 'IGNORED',
                ],
            ], 200),
            'https://api.paystack.co/transaction/verify/*' => \Illuminate\Support\Facades\Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 15_000_000,
                    'currency' => 'NGN',
                    'customer' => ['customer_code' => 'CUS_switch_01'],
                ],
            ], 200),
        ]);

        [$user, $biz1] = $this->createOwnerWithTwoWorkspaces();
        $existingRenewsAt = now()->addDays(15);

        app(\Modules\Subscription\Services\EntitlementService::class)->applyOwnerSubscriptionState($user, [
            'plan' => 'business',
            'subscription_status' => 'active',
            'plan_renews_at' => $existingRenewsAt,
        ], $biz1);

        Sanctum::actingAs($user);

        // Same-cycle monthly checkout on an already-active monthly plan is blocked (422)
        $this->withHeader('X-Organization-Id', $biz1->uuid)
            ->postJson('/api/billing/checkout', [
                'plan' => 'business',
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(422);

        // Switching to annual is allowed and extends plan_renews_at by 1 year from existingRenewsAt
        $checkout = $this->withHeader('X-Organization-Id', $biz1->uuid)
            ->postJson('/api/billing/checkout', [
                'plan' => 'business',
                'billing_cycle' => 'annual',
            ])
            ->assertCreated();

        $this->withHeader('X-Organization-Id', $biz1->uuid)
            ->postJson('/api/billing/verify', [
                'reference' => $checkout->json('reference'),
            ])
            ->assertOk();

        $newRenewsAt = $biz1->fresh()->plan_renews_at;
        $this->assertNotNull($newRenewsAt);
        $this->assertTrue($newRenewsAt->gt($existingRenewsAt->copy()->addMonths(11)));
    }
}
