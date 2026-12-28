<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class IntegrationsSecurityAndLeakTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_integration_secrets_are_encrypted_at_rest_and_never_leaked_in_api_or_audit_logs(): void
    {
        $owner = User::factory()->create(['plan' => 'growth', 'subscription_status' => 'active']);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Secret Safe Co',
            'slug' => 'secret-safe-co',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        app(RoleService::class)->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);
        $owner->forceFill(['active_business_id' => $business->id])->save();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Client',
            'email' => 'client@secret.ng',
            'phone' => '+2348000000001',
        ]);
        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'INV-SEC-1',
            'public_token' => Str::random(32),
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 50000,
            'total_kobo' => 50000,
            'net_payable_kobo' => 50000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $secrets = [
            'paystack_secret_key' => 'sk_live_supersecret_paystack_999',
            'bachs_secret_key' => 'bachs_live_supersecret_888',
            'bachs_webhook_secret' => 'whsec_bachs_supersecret_777',
            'einvoice_api_secret' => 'einvoice_secret_supersecret_666',
            'whatsapp_token' => 'EAAG_whatsapp_supersecret_555',
            'termii_api_key' => 'TL_termii_supersecret_444',
        ];

        // 1. Save Payment + E-invoicing integration secrets
        $bizUpdate = $this->actingAs($owner)->putJson('/api/auth/business', [
            'name' => 'Secret Safe Co',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5,
            'invoice_prefix' => 'INV',
            'paystack_public_key' => 'pk_live_public_123',
            'paystack_secret_key' => $secrets['paystack_secret_key'],
            'bachs_secret_key' => $secrets['bachs_secret_key'],
            'bachs_webhook_secret' => $secrets['bachs_webhook_secret'],
            'preferred_payment_gateway' => 'paystack',
            'einvoice_mode' => 'sandbox',
            'einvoice_provider' => 'nrs_mbs_app',
            'einvoice_client_id' => 'client-123',
            'einvoice_api_secret' => $secrets['einvoice_api_secret'],
        ])->assertOk();

        // 2. Save Messaging channel secrets (WhatsApp + Termii)
        $chaserUpdate = $this->actingAs($owner)->putJson('/api/chasers/settings', [
            'whatsapp_phone_number_id' => '102938475610293',
            'whatsapp_api_version' => 'v20.0',
            'whatsapp_token' => $secrets['whatsapp_token'],
            'termii_sender_id' => 'TynBook',
            'termii_channel' => 'generic',
            'termii_api_key' => $secrets['termii_api_key'],
        ])->assertOk();

        $chaserUpdate->assertJsonPath('settings.has_whatsapp_credentials', true);
        $chaserUpdate->assertJsonPath('settings.has_termii_credentials', true);

        // 3. Check all read endpoints for secret leakage
        $responses = [
            $bizUpdate->getContent(),
            $chaserUpdate->getContent(),
            $this->actingAs($owner)->getJson('/api/auth/me')->assertOk()->getContent(),
            $this->actingAs($owner)->getJson('/api/organizations')->assertOk()->getContent(),
            $this->actingAs($owner)->getJson('/api/chasers/settings')->assertOk()->getContent(),
            $this->getJson("/api/public/invoices/{$invoice->public_token}")->assertOk()->getContent(),
            $this->actingAs($admin)->getJson("/api/admin/companies/{$business->uuid}")->assertOk()->getContent(),
        ];

        foreach ($responses as $body) {
            foreach ($secrets as $secretValue) {
                $this->assertStringNotContainsString($secretValue, (string) $body);
            }
        }

        // 4. Check audit logs never store raw secret values
        $auditDump = json_encode(AuditLog::all()->toArray());
        foreach ($secrets as $secretValue) {
            $this->assertStringNotContainsString($secretValue, (string) $auditDump);
        }

        // 5. Verify secrets are encrypted at rest in DB (not stored as plaintext)
        $rawRow = DB::table('businesses')->where('id', $business->id)->first();
        foreach ($secrets as $col => $secretValue) {
            $this->assertNotNull($rawRow->{$col});
            $this->assertNotSame($secretValue, $rawRow->{$col});
        }

        // 6. Verify clear flags remove stored secrets
        $this->actingAs($owner)->putJson('/api/auth/business', [
            'name' => 'Secret Safe Co',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5,
            'invoice_prefix' => 'INV',
            'clear_paystack_secret_key' => true,
            'clear_bachs_secret_key' => true,
        ])->assertOk();

        $this->actingAs($owner)->putJson('/api/chasers/settings', [
            'clear_whatsapp_token' => true,
            'clear_termii_key' => true,
        ])->assertOk()
            ->assertJsonPath('settings.has_whatsapp_credentials', false)
            ->assertJsonPath('settings.has_termii_credentials', false);

        $fresh = $business->fresh();
        $this->assertNull($fresh->paystack_secret_key);
        $this->assertNull($fresh->bachs_secret_key);
        $this->assertNull($fresh->bachs_webhook_secret);
        $this->assertFalse($fresh->has_whatsapp_credentials);
        $this->assertFalse($fresh->has_termii_credentials);
    }

    public function test_integration_settings_enforce_rbac_and_tenant_isolation(): void
    {
        $ownerA = User::factory()->create();
        $staffA = User::factory()->create();
        $ownerB = User::factory()->create();

        $bizA = Business::create([
            'owner_id' => $ownerA->id,
            'name' => 'Tenant A',
            'slug' => 'tenant-a-int',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        app(RoleService::class)->ensureDefaultRoles($bizA);
        $bizA->users()->attach($ownerA->id, ['role' => 'owner', 'status' => 'active']);
        $bizA->users()->attach($staffA->id, ['role' => 'staff', 'status' => 'active']);
        $staffA->forceFill(['active_business_id' => $bizA->id])->save();

        $bizB = Business::create([
            'owner_id' => $ownerB->id,
            'name' => 'Tenant B',
            'slug' => 'tenant-b-int',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        app(RoleService::class)->ensureDefaultRoles($bizB);
        $bizB->users()->attach($ownerB->id, ['role' => 'owner', 'status' => 'active']);
        $ownerB->forceFill(['active_business_id' => $bizB->id])->save();

        // Staff in Tenant A cannot modify business/integration secrets
        $this->actingAs($staffA)->putJson('/api/auth/business', [
            'name' => 'Tenant A',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5,
            'invoice_prefix' => 'INV',
            'paystack_secret_key' => 'sk_live_hijack',
        ])->assertForbidden();

        $this->actingAs($staffA)->putJson('/api/chasers/settings', [
            'whatsapp_token' => 'EAA_hijack',
        ])->assertForbidden();

        // Owner B cannot target Tenant A via X-Organization-Id header
        $this->actingAs($ownerB)
            ->withHeader('X-Organization-Id', $bizA->uuid)
            ->getJson('/api/chasers/settings')
            ->assertForbidden();

        $this->actingAs($ownerB)
            ->withHeader('X-Organization-Id', $bizA->uuid)
            ->putJson('/api/auth/business', [
                'name' => 'Tenant A',
                'default_vat_rate' => 7.5,
                'default_wht_rate' => 5,
                'invoice_prefix' => 'INV',
                'paystack_secret_key' => 'sk_live_cross_tenant',
            ])
            ->assertForbidden();
    }
}
