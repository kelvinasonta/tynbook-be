<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationMultiTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_edit_and_switch_organizations(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.ng', 'plan' => 'enterprise']);
        Sanctum::actingAs($owner);

        // Create Org 1
        $res1 = $this->postJson('/api/organizations', [
            'name' => 'Lagos Freight Ltd',
            'email' => 'ops@lagosfreight.ng',
            'brand_color' => '#112233',
            'accent_color' => '#C8EE44',
            'tagline' => 'Fast Intra-State Haulage',
        ]);
        $res1->assertCreated()
            ->assertJsonPath('organization.name', 'Lagos Freight Ltd')
            ->assertJsonPath('organization.role', 'owner')
            ->assertJsonPath('organization.is_active', true);

        $org1Id = $res1->json('organization.id');
        $org1Uuid = $res1->json('organization.id');
        $this->assertSame(Business::where('uuid', $org1Uuid)->value('id'), $owner->fresh()->active_business_id);

        // Create Org 2 (automatically becomes active workspace)
        $res2 = $this->postJson('/api/organizations', [
            'name' => 'Abuja Pharma Supplies',
            'email' => 'accounts@abujapharma.ng',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5.0,
        ]);
        $res2->assertCreated()
            ->assertJsonPath('organization.name', 'Abuja Pharma Supplies');

        $org2Id = $res2->json('organization.id');
        $this->assertNotSame($org1Id, $org2Id);
        $this->assertSame(Business::where('uuid', $org2Id)->value('id'), $owner->fresh()->active_business_id);

        // List organizations shows both
        $owner->refresh();
        $this->getJson('/api/organizations')
            ->assertOk()
            ->assertJsonCount(2, 'organizations')
            ->assertJsonPath('active_business_id', $org2Id);

        // Edit Org 1 explicitly
        $this->putJson("/api/organizations/{$org1Uuid}", [
            'name' => 'Lagos Freight & Logistics Ltd',
            'slug' => 'lagos-freight-logistics',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 2.5,
            'invoice_prefix' => 'LFL',
            'brand_color' => '#1B212D',
            'accent_color' => '#C8EE44',
            'website' => 'https://lagosfreight.ng',
        ])->assertOk()
            ->assertJsonPath('organization.name', 'Lagos Freight & Logistics Ltd')
            ->assertJsonPath('organization.slug', 'lagos-freight-logistics')
            ->assertJsonPath('organization.invoice_prefix', 'LFL');

        // Switch back to Org 1
        $this->postJson("/api/organizations/{$org1Uuid}/switch")
            ->assertOk()
            ->assertJsonPath('business.id', $org1Id)
            ->assertJsonPath('role', 'owner');

        $this->assertSame(Business::where('uuid', $org1Uuid)->value('id'), $owner->fresh()->active_business_id);
        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('business.id', $org1Id)
            ->assertJsonCount(2, 'organizations');
    }

    public function test_owner_can_upload_serve_and_remove_organization_logo(): void
    {
        Storage::fake('public');

        $owner = User::factory()->create();
        $org = Business::create(['owner_id' => $owner->id, 'name' => 'Brand Studio NG']);
        $org->users()->attach($owner->id, ['role' => 'owner']);
        $owner->update(['active_business_id' => $org->id]);

        Sanctum::actingAs($owner);

        // SVG or non-image must be rejected
        $badFile = UploadedFile::fake()->create('malicious.svg', 10, 'image/svg+xml');
        $this->post("/api/organizations/{$org->uuid}/logo", ['logo' => $badFile], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        // Valid PNG logo upload
        $png = UploadedFile::fake()->image('logo.png', 200, 200);
        $uploadRes = $this->post("/api/organizations/{$org->uuid}/logo", ['logo' => $png], ['Accept' => 'application/json']);
        $uploadRes->assertOk();

        $logoPath = $org->fresh()->logo_path;
        $this->assertNotNull($logoPath);
        Storage::disk('public')->assertExists($logoPath);
        $this->assertStringContainsString("/api/public/organizations/{$org->uuid}/logo", $uploadRes->json('logo_url'));

        // Public logo endpoint streams the uploaded file
        $this->get("/api/public/organizations/{$org->uuid}/logo")->assertOk();

        // Delete logo
        $this->deleteJson("/api/organizations/{$org->uuid}/logo")
            ->assertOk()
            ->assertJsonPath('business.logo_url', null);

        Storage::disk('public')->assertMissing($logoPath);
        $this->get("/api/public/organizations/{$org->uuid}/logo")->assertNotFound();
    }

    public function test_user_belonging_to_multiple_organizations_sees_strictly_isolated_tenant_data(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $orgA = Business::create(['owner_id' => $owner->id, 'name' => 'Org Alpha', 'invoice_prefix' => 'ALP']);
        $orgA->users()->attach($owner->id, ['role' => 'owner']);

        $orgB = Business::create(['owner_id' => $owner->id, 'name' => 'Org Beta', 'invoice_prefix' => 'BET']);
        $orgB->users()->attach($owner->id, ['role' => 'owner']);

        $custA = Customer::create(['business_id' => $orgA->id, 'name' => 'Alpha Client', 'phone' => '08030000001']);
        $custB = Customer::create(['business_id' => $orgB->id, 'name' => 'Beta Client', 'phone' => '08030000002']);

        $invA = Invoice::create([
            'business_id' => $orgA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'ALP-0001',
            'public_token' => 'tok_alpha_1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 100_000,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $invB = Invoice::create([
            'business_id' => $orgB->id,
            'customer_id' => $custB->id,
            'invoice_number' => 'BET-0001',
            'public_token' => 'tok_beta_1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 250_000,
            'total_kobo' => 250_000,
            'net_payable_kobo' => 250_000,
            'status' => Invoice::STATUS_SENT,
        ]);

        // Active = Org Alpha
        $this->postJson("/api/organizations/{$orgA->uuid}/switch")->assertOk();
        $this->getJson('/api/customers')->assertOk()->assertJsonCount(1, 'customers')->assertJsonFragment(['name' => 'Alpha Client'])->assertJsonMissing(['name' => 'Beta Client']);
        $this->getJson('/api/invoices')->assertOk()->assertJsonCount(1, 'invoices')->assertJsonFragment(['invoice_number' => 'ALP-0001'])->assertJsonMissing(['invoice_number' => 'BET-0001']);
        $this->getJson("/api/invoices/{$invB->uuid}")->assertNotFound();

        // Switch to Org Beta
        $this->postJson("/api/organizations/{$orgB->uuid}/switch")->assertOk();
        $this->getJson('/api/customers')->assertOk()->assertJsonCount(1, 'customers')->assertJsonFragment(['name' => 'Beta Client'])->assertJsonMissing(['name' => 'Alpha Client']);
        $this->getJson('/api/invoices')->assertOk()->assertJsonCount(1, 'invoices')->assertJsonFragment(['invoice_number' => 'BET-0001'])->assertJsonMissing(['invoice_number' => 'ALP-0001']);
        $this->getJson("/api/invoices/{$invA->uuid}")->assertNotFound();

        // Header-scoped request to Org Alpha while active is Org Beta works for authorized member
        $this->withHeader('X-Organization-Id', (string) $orgA->id)
            ->getJson("/api/invoices/{$invA->uuid}")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_number', 'ALP-0001');
    }

    public function test_multi_organization_membership_and_role_based_authorization(): void
    {
        $owner = User::factory()->create(['plan' => 'enterprise']);
        $org = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Enterprise Holdings',
            'plan' => 'enterprise',
        ]);
        $org->users()->attach($owner->id, ['role' => 'owner']);
        $owner->update(['active_business_id' => $org->id]);

        // Pre-existing user who already has their own personal org
        $existingUser = User::factory()->create(['email' => 'ada@finance.ng']);
        $personalOrg = Business::create(['owner_id' => $existingUser->id, 'name' => 'Ada Consulting']);
        $personalOrg->users()->attach($existingUser->id, ['role' => 'owner']);
        $existingUser->update(['active_business_id' => $personalOrg->id]);

        $staffUser = User::factory()->create(['email' => 'staff@enterprise.ng']);

        Sanctum::actingAs($owner);

        // Owner invites existingUser as finance and staffUser as staff
        $this->postJson('/api/team/invite', [
            'name' => 'Ada Finance',
            'email' => 'ada@finance.ng',
            'role' => 'finance',
        ])->assertCreated();

        $this->postJson('/api/team/invite', [
            'name' => 'Tunde Staff',
            'email' => 'staff@enterprise.ng',
            'role' => 'staff',
        ])->assertCreated();

        // Ada now belongs to 2 organizations (Ada Consulting + Enterprise Holdings)
        Sanctum::actingAs($existingUser);
        $this->getJson('/api/organizations')
            ->assertOk()
            ->assertJsonCount(2, 'organizations');

        // Ada switches to Enterprise Holdings where her role is finance
        $this->postJson("/api/organizations/{$org->uuid}/switch")
            ->assertOk()
            ->assertJsonPath('role', 'finance');

        // Finance user CANNOT edit org settings, upload logo, invite team, or change billing
        $this->putJson("/api/organizations/{$org->uuid}", [
            'name' => 'Hacked Name',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
        ])->assertForbidden();

        $this->postJson('/api/team/invite', [
            'name' => 'Rogue',
            'email' => 'rogue@example.ng',
            'role' => 'staff',
        ])->assertForbidden();

        $this->postJson('/api/billing/checkout', ['plan' => 'starter'])->assertForbidden();

        // Setup invoice & pending payment for permission checks
        $customer = Customer::create(['business_id' => $org->id, 'name' => 'Corp Buyer', 'phone' => '08035550000']);
        $invoice = Invoice::create([
            'business_id' => $org->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'ENT-0001',
            'public_token' => 'tok_ent_1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 500_000,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'status' => Invoice::STATUS_SENT,
        ]);
        $pendingPayment = Payment::create([
            'business_id' => $org->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 500_000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_PENDING,
            'reference' => 'TRF-111',
            'paid_at' => now(),
        ]);

        // Staff user CANNOT verify payments, void invoices, export CSV, or view audit logs
        Sanctum::actingAs($staffUser);
        $this->postJson("/api/payments/{$pendingPayment->uuid}/verify", ['approve' => true])->assertForbidden();
        $this->postJson("/api/invoices/{$invoice->uuid}/void")->assertForbidden();
        $this->get('/api/invoices/export/csv')->assertForbidden();
        $this->getJson('/api/audit-logs')->assertForbidden();

        // Finance user CAN verify payments and export CSV
        Sanctum::actingAs($existingUser);
        $this->postJson("/api/payments/{$pendingPayment->uuid}/verify", ['approve' => true])->assertOk();
        $this->get('/api/invoices/export/csv')->assertOk();

        // Outsider CANNOT access or switch to Enterprise Holdings or spoof X-Organization-Id
        $outsider = User::factory()->create();
        $outsiderOrg = Business::create(['owner_id' => $outsider->id, 'name' => 'Outsider Org']);
        $outsiderOrg->users()->attach($outsider->id, ['role' => 'owner']);
        $outsider->update(['active_business_id' => $outsiderOrg->id]);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/organizations/{$org->uuid}")->assertForbidden();
        $this->postJson("/api/organizations/{$org->uuid}/switch")->assertForbidden();
        $this->withHeader('X-Organization-Id', (string) $org->id)
            ->getJson('/api/invoices')
            ->assertForbidden();

        // Owner removes Ada -> Ada's active_business_id falls back to Ada Consulting & access to org is revoked
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/team/{$existingUser->uuid}")->assertOk();

        $this->assertSame($personalOrg->id, $existingUser->fresh()->active_business_id);

        Sanctum::actingAs($existingUser);
        $this->postJson("/api/organizations/{$org->uuid}/switch")->assertForbidden();
        $this->withHeader('X-Organization-Id', (string) $org->id)
            ->getJson('/api/customers')
            ->assertForbidden();
    }

    public function test_x_organization_id_uuid_pins_workspace_across_concurrent_switches(): void
    {
        $user = User::factory()->create();
        $orgA = Business::create(['owner_id' => $user->id, 'name' => 'Alpha Supplies']);
        $orgA->users()->attach($user->id, ['role' => 'owner']);
        $orgB = Business::create(['owner_id' => $user->id, 'name' => 'Beta Logistics']);
        $orgB->users()->attach($user->id, ['role' => 'owner']);
        $user->update(['active_business_id' => $orgA->id]);

        Customer::create(['business_id' => $orgA->id, 'name' => 'Alpha Client', 'phone' => '08031110001']);
        Customer::create(['business_id' => $orgB->id, 'name' => 'Beta Client', 'phone' => '08031110002']);

        Sanctum::actingAs($user);

        // Simulate a second tab switching the server-side active_business_id to Org B
        $this->postJson("/api/organizations/{$orgB->uuid}/switch")
            ->assertOk()
            ->assertJsonPath('business.id', $orgB->uuid);

        // Tab 1 pinned to Org A via X-Organization-Id UUID must still only see Org A data
        $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('business.id', $orgA->uuid);

        $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->getJson('/api/customers')
            ->assertOk()
            ->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.name', 'Alpha Client');

        // Unauthorized organization UUID must be rejected with 403
        $outsider = User::factory()->create();
        $outsiderOrg = Business::create(['owner_id' => $outsider->id, 'name' => 'Private Co']);
        $outsiderOrg->users()->attach($outsider->id, ['role' => 'owner']);

        $this->withHeader('X-Organization-Id', $outsiderOrg->uuid)
            ->getJson('/api/customers')
            ->assertForbidden();

        // Security headers prevent proxy/browser cross-tenant caching and referrer leakage
        $secured = $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->getJson('/api/customers')
            ->assertOk();
        $secured->assertHeader('X-Content-Type-Options', 'nosniff');
        $secured->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString('no-store', (string) $secured->headers->get('Cache-Control'));
        $this->assertStringContainsString('X-Organization-Id', (string) $secured->headers->get('Vary'));
    }

    public function test_owner_can_set_rotate_and_clear_paystack_secret_key_without_leaking_secret(): void
    {
        $owner = User::factory()->create();
        $org = Business::create(['owner_id' => $owner->id, 'name' => 'Gateway Org']);
        $org->users()->attach($owner->id, ['role' => 'owner']);
        $owner->update(['active_business_id' => $org->id]);

        Sanctum::actingAs($owner);

        // Initially not configured
        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('business.has_paystack_credentials', false);

        // Set initial secret key
        $setRes = $this->putJson("/api/organizations/{$org->uuid}", [
            'name' => $org->name,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
            'paystack_secret_key' => 'sk_test_initial_12345',
        ])->assertOk();

        $setRes->assertJsonPath('business.has_paystack_credentials', true);
        $this->assertStringNotContainsString('sk_test_initial_12345', $setRes->getContent());
        $this->assertArrayNotHasKey('paystack_secret_key', $setRes->json('business'));
        $this->assertSame('sk_test_initial_12345', $org->fresh()->paystack_secret_key);

        // Audit logs must never store the raw secret
        $auditRes = $this->getJson('/api/audit-logs')->assertOk();
        $this->assertStringNotContainsString('sk_test_initial_12345', $auditRes->getContent());

        // Blank input must preserve the existing secret key
        $blankRes = $this->putJson("/api/organizations/{$org->uuid}", [
            'name' => $org->name,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
            'paystack_secret_key' => '',
        ])->assertOk();

        $blankRes->assertJsonPath('business.has_paystack_credentials', true);
        $this->assertSame('sk_test_initial_12345', $org->fresh()->paystack_secret_key);

        // Explicit clear removes the stored secret key
        $clearRes = $this->putJson("/api/organizations/{$org->uuid}", [
            'name' => $org->name,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
            'clear_paystack_secret_key' => true,
        ])->assertOk();

        $clearRes->assertJsonPath('business.has_paystack_credentials', false);
        $this->assertNull($org->fresh()->paystack_secret_key);
    }
}
