<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Tests\TestCase;

class AdminMailboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_super_admin_cannot_access_mailbox_endpoints(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => false,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/mailbox/accounts')
            ->assertStatus(403);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/mailbox/messages')
            ->assertStatus(403);
    }

    public function test_super_admin_can_manage_multiple_encrypted_mailbox_accounts(): void
    {
        $admin = User::factory()->create([
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/mailbox/messages')
            ->assertOk()
            ->assertJson([
                'configured' => false,
                'messages' => [],
            ]);

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/mailbox/accounts', [
                'label' => 'Support Inbox',
                'from_name' => 'TynBook Support',
                'from_address' => 'support@tyn.com',
                'imap_host' => 'imap.tyn.com',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_username' => 'support@tyn.com',
                'imap_password' => 'super-secret-imap',
                'smtp_host' => 'smtp.tyn.com',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'support@tyn.com',
                'smtp_password' => 'super-secret-smtp',
            ])
            ->assertCreated();

        $second = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/mailbox/accounts', [
                'label' => 'Billing Inbox',
                'from_name' => 'TynBook Billing',
                'from_address' => 'billing@tyn.com',
                'imap_host' => 'imap.tyn.com',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_username' => 'billing@tyn.com',
                'imap_password' => 'billing-secret-imap',
                'smtp_host' => 'smtp.tyn.com',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'billing@tyn.com',
                'smtp_password' => 'billing-secret-smtp',
            ])
            ->assertCreated();

        $this->assertCount(2, $second->json('accounts'));
        $this->assertStringNotContainsString('super-secret-imap', $first->getContent());
        $this->assertStringNotContainsString('billing-secret-smtp', $second->getContent());

        $billingId = $second->json('account.id');
        $deleted = $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/mailbox/accounts/{$billingId}")
            ->assertOk();

        $this->assertCount(1, $deleted->json('accounts'));
    }
}
