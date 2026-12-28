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

    public function test_invoice_and_import_quotas_ignore_quotes_and_enforce_plan_limits(): void
    {
        $owner = User::factory()->create([
            'email' => 'quotatest@tynbook.ng',
            'plan' => 'starter',
            'subscription_status' => 'active',
        ]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Quota Co',
            'slug' => 'quota-co',
            'plan' => 'starter',
            'subscription_status' => 'active',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner']);
        $owner->forceFill(['active_business_id' => $business->id])->save();

        $entitlements = app(EntitlementService::class);
        $this->assertSame(100, $entitlements->planFor($business)['monthly_invoices_limit']);

        $owner->forceFill(['plan' => 'growth', 'plan_renews_at' => now()->addMonth()])->save();
        $business->forceFill(['plan' => 'growth', 'plan_renews_at' => now()->addMonth()])->save();
        $business->unsetRelation('owner');
        $this->assertSame(500, $entitlements->planFor($business)['monthly_invoices_limit']);

        $owner->forceFill(['plan' => 'enterprise', 'plan_renews_at' => now()->addMonth()])->save();
        $business->forceFill(['plan' => 'enterprise', 'plan_renews_at' => now()->addMonth()])->save();
        $business->unsetRelation('owner');
        $this->assertNull($entitlements->planFor($business)['monthly_invoices_limit']);
        $this->assertSame(5, $entitlements->workspacesLimitFor($business));

        // Quotations must NOT count toward Starter invoice quota
        $owner->forceFill(['plan' => 'starter'])->save();
        $business->forceFill(['plan' => 'starter'])->save();
        $business->unsetRelation('owner');
        config(['billing.plans.starter.monthly_invoices_limit' => 1]);

        $customer = \Modules\Customers\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Ltd',
            'email' => 'acme@example.com',
            'phone' => '08000000001',
            'customer_type' => 'business',
            'currency' => 'NGN',
        ]);

        \Modules\Invoicing\Models\Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => \Modules\Invoicing\Models\Invoice::DOC_QUOTATION,
            'invoice_number' => 'QUO-001',
            'public_token' => 'tok-quo-001',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'status' => \Modules\Invoicing\Models\Invoice::STATUS_DRAFT,
            'subtotal_kobo' => 10000,
            'total_kobo' => 10000,
            'net_payable_kobo' => 10000,
        ]);

        $this->assertTrue($entitlements->canCreateInvoice($business));

        // CSV import enforces monthly_invoices_limit (1) and blocks the 2nd invoice row
        $csv = "Customer Name,Customer Email,Amount NGN\nAcme Ltd,acme@example.com,5000\nAcme Ltd,acme@example.com,7000\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('invoices.csv', $csv);
        $importResult = app(\Modules\Invoicing\Actions\ImportInvoicesAction::class)
            ->execute($business, $owner, $file, '127.0.0.1');

        $this->assertSame(1, $importResult['imported_count']);
        $this->assertSame(1, $importResult['skipped_count']);
        $this->assertFalse($entitlements->canCreateInvoice($business));

        // Quote import enforces customers_limit (1) when creating new customers, while still allowing quotes for existing customers
        config(['billing.plans.starter.customers_limit' => 1]);
        $quoteCsv = "Customer Name,Customer Email,Amount NGN\nAcme Ltd,acme@example.com,3000\nNew Client Co,new@example.com,4000\n";
        $quoteFile = \Illuminate\Http\UploadedFile::fake()->createWithContent('quotes.csv', $quoteCsv);
        $quoteImportResult = app(\Modules\Invoicing\Actions\ImportQuotesAction::class)
            ->execute($business, $owner, $quoteFile, '127.0.0.1');

        $this->assertSame(1, $quoteImportResult['imported_count']);
        $this->assertSame(1, $quoteImportResult['skipped_count']);

        // Bulk delete removes customers without invoices/quotes and skips those with existing documents
        $extraA = \Modules\Customers\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Bulk Delete A',
            'email' => 'bulka@example.com',
            'phone' => '08000000002',
            'customer_type' => 'business',
            'currency' => 'NGN',
        ]);
        $extraB = \Modules\Customers\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Bulk Delete B',
            'email' => 'bulkb@example.com',
            'phone' => '08000000003',
            'customer_type' => 'business',
            'currency' => 'NGN',
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($owner);
        $this->postJson('/api/customers/bulk-delete', [
            'ids' => [$customer->uuid, $extraA->uuid, $extraB->id],
        ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('skipped_count', 1);

        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('customers', ['id' => $extraA->id]);
        $this->assertSoftDeleted('customers', ['id' => $extraB->id]);

        // Bulk delete draft quotes & draft invoices (skips sent/issued docs), then allows deleting the freed customer
        $draftQuoteIds = \Modules\Invoicing\Models\Invoice::where('business_id', $business->id)
            ->whereIn('document_type', [\Modules\Invoicing\Models\Invoice::DOC_QUOTATION, \Modules\Invoicing\Models\Invoice::DOC_PROFORMA])
            ->where('status', \Modules\Invoicing\Models\Invoice::STATUS_DRAFT)
            ->pluck('uuid')
            ->all();

        $sentInvoice = \Modules\Invoicing\Models\Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => \Modules\Invoicing\Models\Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-SENT-DEL-1',
            'public_token' => 'tok-sent-del-1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'status' => \Modules\Invoicing\Models\Invoice::STATUS_SENT,
            'subtotal_kobo' => 50000,
            'total_kobo' => 50000,
            'net_payable_kobo' => 50000,
        ]);

        $draftInvoice = \Modules\Invoicing\Models\Invoice::where('business_id', $business->id)
            ->where('document_type', \Modules\Invoicing\Models\Invoice::DOC_INVOICE)
            ->where('status', \Modules\Invoicing\Models\Invoice::STATUS_DRAFT)
            ->firstOrFail();

        // Bulk delete all draft quotes
        $this->postJson('/api/quotes/bulk-delete-drafts', [
            'ids' => $draftQuoteIds,
        ])
            ->assertOk()
            ->assertJsonPath('deleted_count', count($draftQuoteIds))
            ->assertJsonPath('skipped_count', 0);

        // Bulk delete draft invoices (deletes draftInvoice, skips sentInvoice)
        $this->postJson('/api/invoices/bulk-delete-drafts', [
            'ids' => [$draftInvoice->uuid, $sentInvoice->uuid],
        ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('skipped_count', 1);

        $this->assertDatabaseHas('invoices', ['id' => $sentInvoice->id]);
        $this->assertDatabaseMissing('invoices', ['id' => $draftInvoice->id]);

        // Now delete the remaining sentInvoice manually in test & verify customer can be bulk deleted
        $sentInvoice->delete();
        $this->postJson('/api/customers/bulk-delete', [
            'ids' => [$customer->uuid],
        ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('skipped_count', 0);
        $this->assertSoftDeleted('customers', ['id' => $customer->id]);
    }
}
