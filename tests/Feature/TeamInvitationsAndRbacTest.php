<?php

namespace Tests\Feature;

use Modules\Notifications\Mail\TeamInvitationMail;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Workspace\Models\Role;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamInvitationsAndRbacTest extends TestCase
{
    use RefreshDatabase;

    private function createBusinessOwner(): array
    {
        $owner = User::factory()->create(['email' => 'owner@collectng.ng', 'plan' => 'business']);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Lagos Meridian Ltd',
            'plan' => 'business',
        ]);
        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        return [$owner, $business];
    }

    public function test_default_roles_and_twelve_domain_permission_catalog_are_available(): void
    {
        [$owner] = $this->createBusinessOwner();
        Sanctum::actingAs($owner);

        $res = $this->getJson('/api/roles');
        $res->assertOk();

        $slugs = collect($res->json('roles'))->pluck('slug')->all();
        foreach (['owner', 'administrator', 'manager', 'accountant', 'finance', 'sales', 'staff'] as $expected) {
            $this->assertContains($expected, $slugs);
        }

        $groups = collect($res->json('catalog'))->pluck('group')->all();
        foreach ([
            'dashboard', 'customers', 'invoices', 'quotes', 'receipts', 'payments',
            'reports', 'team', 'templates', 'settings', 'integrations', 'billing',
        ] as $domain) {
            $this->assertContains($domain, $groups);
        }
    }

    public function test_email_invitation_send_resend_revoke_and_accept_lifecycle(): void
    {
        Mail::fake();
        [$owner, $business] = $this->createBusinessOwner();
        Sanctum::actingAs($owner);

        // Send invitation
        $sendRes = $this->postJson('/api/team/invitations', [
            'name' => 'Kemi Accountant',
            'email' => 'kemi@meridian.ng',
            'role' => 'accountant',
        ]);
        $sendRes->assertCreated()
            ->assertJsonPath('invitation.status', 'pending')
            ->assertJsonPath('invitation.role', 'accountant');

        Mail::assertSent(TeamInvitationMail::class, 1);
        $invId = $sendRes->json('invitation.id');
        $token = TeamInvitation::where('uuid', $invId)->firstOrFail()->token;

        // Resend invitation
        $this->postJson("/api/team/invitations/{$invId}/resend")
            ->assertOk();
        Mail::assertSent(TeamInvitationMail::class, 2);

        // Revoke invitation -> cannot be accepted afterwards
        $this->postJson("/api/team/invitations/{$invId}/revoke")
            ->assertOk()
            ->assertJsonPath('invitation.status', 'revoked');

        $this->postJson("/api/public/invitations/{$token}/accept", [
            'password' => 'SecretPass123!',
        ])->assertUnprocessable();

        // Send a fresh invitation and accept it
        $freshRes = $this->postJson('/api/team/invitations', [
            'name' => 'Kemi Accountant',
            'email' => 'kemi@meridian.ng',
            'role' => 'accountant',
        ])->assertCreated();
        $freshToken = TeamInvitation::where('uuid', $freshRes->json('invitation.id'))->firstOrFail()->token;

        $this->getJson("/api/public/invitations/{$freshToken}")
            ->assertOk()
            ->assertJsonPath('invitation.role', 'accountant')
            ->assertJsonPath('invitation.existing_user', false);

        // A different signed-in user cannot hijack another user's invitation
        $this->postJson("/api/public/invitations/{$freshToken}/accept", [
            'password' => 'SecretPass123!',
        ])->assertForbidden();

        // Clear owner session to simulate recipient accepting the invitation
        $this->app['auth']->forgetGuards();

        $acceptRes = $this->postJson("/api/public/invitations/{$freshToken}/accept", [
            'password' => 'SecretPass123!',
        ]);
        $acceptRes->assertOk()
            ->assertJsonPath('role', 'accountant')
            ->assertJsonPath('business.id', $business->uuid);

        $this->assertContains('reports.export', $acceptRes->json('permissions'));
        $this->assertNotContains('billing.manage', $acceptRes->json('permissions'));

        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $business->id,
            'action' => 'team.invitation_accepted',
        ]);
    }

    public function test_custom_role_crud_and_individual_permission_overrides_are_enforced_on_backend(): void
    {
        [$owner, $business] = $this->createBusinessOwner();
        $staff = User::factory()->create(['email' => 'staff@meridian.ng']);
        $staffRole = app(RoleService::class)->resolveRole($business, 'staff');
        $business->users()->attach($staff->id, [
            'role' => 'staff',
            'role_id' => $staffRole?->id,
            'status' => 'active',
        ]);
        $staff->update(['active_business_id' => $business->id]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Client Zero',
            'phone' => '08030001234',
        ]);

        Sanctum::actingAs($owner);

        // Create custom role
        $roleRes = $this->postJson('/api/roles', [
            'name' => 'Regional Auditor',
            'description' => 'Read & export invoices and reports',
            'permissions' => ['dashboard.view', 'invoices.view', 'reports.view', 'reports.export'],
        ]);
        $roleRes->assertCreated()->assertJsonPath('role.slug', 'regional-auditor');
        $customRoleId = $roleRes->json('role.id');

        // Edit custom role
        $this->putJson("/api/roles/{$customRoleId}", [
            'name' => 'Senior Regional Auditor',
            'permissions' => ['dashboard.view', 'invoices.view', 'reports.view', 'reports.export', 'receipts.view'],
        ])->assertOk()->assertJsonPath('role.name', 'Senior Regional Auditor');

        // Customize individual permissions for staff: grant invoices.export, revoke invoices.create
        $this->putJson("/api/team/{$staff->uuid}/permissions", [
            'grant' => ['invoices.export'],
            'revoke' => ['invoices.create'],
        ])->assertOk();

        // Verify backend enforces effective permissions on staff
        Sanctum::actingAs($staff);
        $this->get('/api/invoices/export/csv')->assertOk();
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Test', 'quantity' => 1, 'unit_price_kobo' => 10_000]],
        ])->assertForbidden();

        // System role cannot be deleted; unused custom role can be deleted
        Sanctum::actingAs($owner);
        $systemStaffId = Role::where('business_id', $business->id)->where('slug', 'staff')->value('uuid');
        $this->deleteJson("/api/roles/{$systemStaffId}")->assertUnprocessable();
        $this->deleteJson("/api/roles/{$customRoleId}")->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $business->id,
            'action' => 'team.member_permissions_updated',
        ]);
    }

    public function test_member_suspension_and_privilege_escalation_guards(): void
    {
        [$owner, $business] = $this->createBusinessOwner();
        $admin = User::factory()->create(['email' => 'admin@meridian.ng']);
        $adminRole = app(RoleService::class)->resolveRole($business, 'administrator');
        $business->users()->attach($admin->id, [
            'role' => 'administrator',
            'role_id' => $adminRole?->id,
            'status' => 'active',
        ]);
        $admin->update(['active_business_id' => $business->id]);

        $member = User::factory()->create(['email' => 'sales@meridian.ng']);
        $salesRole = app(RoleService::class)->resolveRole($business, 'sales');
        $business->users()->attach($member->id, [
            'role' => 'sales',
            'role_id' => $salesRole?->id,
            'status' => 'active',
        ]);
        $member->update(['active_business_id' => $business->id]);

        // Privilege escalation guards for Administrator (who lacks billing.manage)
        Sanctum::actingAs($admin);

        // Cannot invite or promote to owner
        $this->postJson('/api/team/invitations', [
            'name' => 'Fake Owner',
            'email' => 'fake@meridian.ng',
            'role' => 'owner',
        ])->assertForbidden();

        $this->patchJson("/api/team/{$member->uuid}/role", ['role' => 'owner'])->assertForbidden();

        // Cannot modify owner role or permissions
        $this->patchJson("/api/team/{$owner->uuid}/role", ['role' => 'staff'])->assertForbidden();
        $this->putJson("/api/team/{$owner->uuid}/permissions", ['grant' => [], 'revoke' => ['billing.manage']])
            ->assertForbidden();

        // Cannot grant billing.manage (permission admin lacks) via custom role or member override
        $this->postJson('/api/roles', [
            'name' => 'Sneaky Billing',
            'permissions' => ['billing.manage'],
        ])->assertForbidden();

        $this->putJson("/api/team/{$member->uuid}/permissions", [
            'grant' => ['billing.manage'],
            'revoke' => [],
        ])->assertForbidden();

        // Cannot modify own role
        $this->patchJson("/api/team/{$admin->uuid}/role", ['role' => 'sales'])->assertForbidden();

        // Owner suspends sales member -> member is immediately locked out (403)
        Sanctum::actingAs($owner);
        $this->patchJson("/api/team/{$member->uuid}/status", ['status' => 'suspended'])
            ->assertOk()
            ->assertJsonPath('status', 'suspended');

        Sanctum::actingAs($member);
        $this->withHeader('X-Organization-Id', (string) $business->id)
            ->getJson('/api/customers')
            ->assertForbidden();
        $this->postJson("/api/organizations/{$business->uuid}/switch")->assertForbidden();

        // Owner reactivates sales member -> access restored
        Sanctum::actingAs($owner);
        $this->patchJson("/api/team/{$member->uuid}/status", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('status', 'active');

        Sanctum::actingAs($member);
        $this->withHeader('X-Organization-Id', (string) $business->id)
            ->getJson('/api/customers')
            ->assertOk();
    }
}
