<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Modules\Subscription\Services\EntitlementService;
use Tests\TestCase;

class PublicPlansTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(EntitlementService::class)->forgetPlansCache();
    }

    public function test_public_plans_endpoint_reflects_live_super_admin_updates_and_active_flag(): void
    {
        $initial = $this->getJson('/api/public/plans')
            ->assertOk()
            ->assertJsonPath('currency', 'NGN')
            ->assertJsonCount(3, 'plans');

        $this->assertSame('starter', $initial->json('plans.0.plan_key'));
        $this->assertSame('business', $initial->json('plans.1.plan_key'));
        $this->assertSame('enterprise', $initial->json('plans.2.plan_key'));

        $admin = User::factory()->create([
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Super Admin updates Business plan name, price, quota, and custom features
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/admin/plans/business', [
                'name' => 'Growth Pro',
                'price_kobo' => 2_000_000, // ₦20,000/mo
                'monthly_invoices_limit' => 750,
                'team_members_limit' => 10,
                'features' => ['Up to 750 invoices / month', '10 team seats', 'Priority WhatsApp chasers'],
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('plan.name', 'Growth Pro');

        // Public plans endpoint immediately returns updated pricing & recomputed annual price (10 months)
        $updated = $this->getJson('/api/public/plans')->assertOk();
        $this->assertSame('Growth Pro', $updated->json('plans.1.name'));
        $this->assertSame(2_000_000, $updated->json('plans.1.price_kobo'));
        $this->assertSame(20_000_000, $updated->json('plans.1.annual_price_kobo'));
        $this->assertSame(750, $updated->json('plans.1.monthly_invoices_limit'));
        $this->assertSame(10, $updated->json('plans.1.team_members_limit'));
        $this->assertSame(
            ['Up to 750 invoices / month', '10 team seats', 'Priority WhatsApp chasers'],
            $updated->json('plans.1.features')
        );

        // Updating price without sending features preserves existing features (never wipes them)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/admin/plans/business', [
                'name' => 'Growth Pro',
                'price_kobo' => 2_200_000,
                'monthly_invoices_limit' => 800,
                'team_members_limit' => 12,
                'is_active' => true,
            ])
            ->assertOk();

        $preserved = $this->getJson('/api/public/plans')->assertOk();
        $this->assertSame(2_200_000, $preserved->json('plans.1.price_kobo'));
        $this->assertSame(
            ['Up to 750 invoices / month', '10 team seats', 'Priority WhatsApp chasers'],
            $preserved->json('plans.1.features')
        );

        // Deactivating a plan hides it from public pricing
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/admin/plans/enterprise', [
                'name' => 'Enterprise',
                'price_kobo' => 4_500_000,
                'is_active' => false,
            ])
            ->assertOk();

        $filtered = $this->getJson('/api/public/plans')
            ->assertOk()
            ->assertJsonCount(2, 'plans');

        $keys = array_column($filtered->json('plans'), 'plan_key');
        $this->assertSame(['starter', 'business'], $keys);
    }
}
