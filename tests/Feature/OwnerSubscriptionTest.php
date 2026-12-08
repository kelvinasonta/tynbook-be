<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class OwnerSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_plan_syncs_across_workspaces_and_locks_extra_on_downgrade(): void
    {
        $user = User::factory()->create(['plan' => 'enterprise']);

        $biz1 = Business::create([
            'owner_id' => $user->id,
            'name' => 'Primary Co',
            'email' => 'primary@co.ng',
            'phone' => '08011111111',
            'plan' => 'enterprise',
            'status' => 'active',
        ]);

        $biz2 = Business::create([
            'owner_id' => $user->id,
            'name' => 'Branch Two',
            'email' => 'branch@co.ng',
            'phone' => '08022222222',
            'plan' => 'starter',
            'status' => 'active',
        ]);

        $roles = app(RoleService::class);
        foreach ([$biz1, $biz2] as $biz) {
            $roles->ensureDefaultRoles($biz);
            $ownerRole = $roles->resolveRole($biz, 'owner');
            $biz->users()->attach($user->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
        }

        $user->forceFill(['active_business_id' => $biz1->id])->save();

        $entitlements = app(EntitlementService::class);
        // Both workspaces inherit owner's Enterprise plan
        $this->assertSame('enterprise', $entitlements->resolveEffectivePlanId($biz2->fresh()));

        // Demoting owner to starter keeps primary active and locks extra workspace
        $entitlements->syncOwnerWorkspaces($user->fresh(), 'starter');
        $this->assertSame('active', $biz1->fresh()->status);
        $this->assertSame('plan_locked', $biz2->fresh()->status);
        $this->assertSame('starter', $biz2->fresh()->plan);

        Sanctum::actingAs($user->fresh());
        $this->postJson("/api/organizations/{$biz2->uuid}/switch")
            ->assertStatus(402)
            ->assertJson(['code' => 'plan_upgrade_required', 'required_plan' => 'enterprise']);

        // Re-upgrading to enterprise unlocks the extra workspace
        $entitlements->syncOwnerWorkspaces($user->fresh(), 'enterprise');
        $this->assertSame('active', $biz2->fresh()->status);
        $this->assertSame('enterprise', $biz2->fresh()->plan);

        // Creating a brand-new workspace inherits the owner's active subscription
        $createRes = $this->postJson('/api/organizations', [
            'name' => 'Branch Three Ltd',
        ])->assertStatus(201);

        $createRes->assertJsonPath('business.plan', 'enterprise')
            ->assertJsonPath('organization.plan', 'enterprise');

        // Enforcing configurable Enterprise workspace cap (e.g., 3 workspaces max)
        config(['billing.plans.enterprise.workspaces_limit' => 3]);
        $this->postJson('/api/organizations', [
            'name' => 'Branch Four Ltd',
        ])
            ->assertStatus(402)
            ->assertJson([
                'code' => 'workspace_limit_reached',
                'limit' => 3,
                'current' => 3,
            ]);
    }
}
