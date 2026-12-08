<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class AuthAuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_and_logout_are_recorded_in_audit_logs(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('SecretPass123!'),
        ]);

        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Audit Auth Ltd',
            'email' => 'owner@auditauth.ng',
            'phone' => '08055554444',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $loginRes = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'SecretPass123!',
        ])->assertOk()
            ->assertJsonMissingPath('user.uuid')
            ->assertJsonMissingPath('business.uuid')
            ->assertJsonPath('user.id', $user->uuid)
            ->assertJsonPath('business.id', $business->uuid);

        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'action' => 'auth.login',
        ]);

        $token = $loginRes->json('token');

        $this->withToken($token)
            ->getJson('/api/audit-logs')
            ->assertOk()
            ->assertJsonMissingPath('audit_logs.0.uuid')
            ->assertJsonMissingPath('audit_logs.0.business_id')
            ->assertJsonMissingPath('audit_logs.0.user_id')
            ->assertJsonMissingPath('audit_logs.0.subject_id')
            ->assertJsonPath('audit_logs.0.user.id', $user->uuid)
            ->assertJsonPath('actors.0.id', $user->uuid);

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'action' => 'auth.logout',
        ]);
    }
}
