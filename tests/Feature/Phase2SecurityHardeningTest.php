<?php

namespace Tests\Feature;

use App\Services\AdminImapClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class Phase2SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_mailbox_blocks_ssrf_hosts_and_imap_client_blocks_crlf_and_xss(): void
    {
        $admin = User::factory()->create([
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/mailbox/accounts', [
                'from_name' => 'Support',
                'from_address' => 'support@tynbook.com',
                'imap_host' => '127.0.0.1',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_username' => 'support@tynbook.com',
                'imap_password' => 'secret',
                'smtp_host' => 'smtp.example.com',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'support@tynbook.com',
                'smtp_password' => 'secret',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['imap_host']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/mailbox/accounts', [
                'from_name' => 'Support',
                'from_address' => 'support@tynbook.com',
                'imap_host' => 'imap.example.com',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_username' => 'support@tynbook.com',
                'imap_password' => 'secret',
                'smtp_host' => '169.254.169.254',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'support@tynbook.com',
                'smtp_password' => 'secret',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_host']);

        $client = new AdminImapClient('imap.example.com', 993, 'ssl', 'user', 'pass');

        $quote = new ReflectionMethod($client, 'quote');
        $quote->setAccessible(true);

        $threw = false;
        try {
            $quote->invoke($client, "INBOX\r\nLOGOUT");
        } catch (RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'CRLF in IMAP quote() must throw RuntimeException.');

        $sanitize = new ReflectionMethod($client, 'sanitizeHtml');
        $sanitize->setAccessible(true);
        $clean = (string) $sanitize->invoke($client, '<p onclick="alert(1)">Hello</p><script>alert(2)</script><a href="javascript:alert(3)">Click</a>');

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('Hello', $clean);
    }

    public function test_customer_portal_rejects_suspended_or_archived_businesses(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Suspended Portal Biz',
            'slug' => 'suspended-portal-biz',
            'currency' => 'NGN',
            'plan' => 'business',
            'status' => 'suspended',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Portal Client',
            'phone' => '08030000099',
            'portal_token' => 'portal-token-suspended-test-1234567890',
            'portal_enabled' => true,
        ]);

        $this->getJson("/api/public/portal/{$customer->portal_token}")
            ->assertStatus(403);
    }

    public function test_ensure_module_enabled_enforces_membership_even_without_org_header(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $member = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Org Guard Biz',
            'slug' => 'org-guard-biz',
            'currency' => 'NGN',
            'plan' => 'business',
            'status' => 'active',
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $roles->resolveRole($business, 'owner')?->id,
        ]);
        $business->users()->attach($member->id, [
            'role' => 'staff',
            'role_id' => $roles->resolveRole($business, 'staff')?->id,
            'status' => 'suspended',
        ]);
        $member->forceFill(['active_business_id' => $business->id])->save();

        $res = $this->actingAs($member, 'sanctum')->getJson('/api/invoices');
        $this->assertContains($res->getStatusCode(), [403, 404]);

        $business->forceFill(['status' => 'plan_locked'])->save();
        $owner->forceFill(['active_business_id' => $business->id])->save();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/invoices')
            ->assertStatus(402);
    }
}
