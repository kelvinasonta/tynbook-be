<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_registration_provisions_isolated_tables_and_indexes(): void
    {
        $resA = $this->postJson('/api/auth/register', [
            'name' => 'Ada Alpha',
            'email' => 'ada@alpha.ng',
            'password' => 'secret123',
            'business_name' => 'Alpha Trading Ltd',
        ])->assertCreated();

        $resB = $this->postJson('/api/auth/register', [
            'name' => 'Bola Beta',
            'email' => 'bola@beta.ng',
            'password' => 'secret123',
            'business_name' => 'Beta Logistics Ltd',
        ])->assertCreated();

        $bizA = Business::where('uuid', $resA->json('business.id'))->firstOrFail();
        $bizB = Business::where('uuid', $resB->json('business.id'))->firstOrFail();

        $this->assertNotNull($bizA->tenant_provisioned_at);
        $this->assertNotNull($bizB->tenant_provisioned_at);
        $this->assertMatchesRegularExpression('/^db_[a-z0-9_]+_[a-z0-9]{7}$/', (string) $bizA->tenant_schema);
        $this->assertMatchesRegularExpression('/^db_beta_logistics_ltd_[a-z0-9]{7}$/', (string) $bizB->tenant_schema);

        $manager = app(TenantDatabaseManager::class);
        $tablesA = $manager->listTables($bizA);
        $indexesA = $manager->listIndexes($bizA);

        $this->assertContains('expenses', $tablesA);
        $this->assertContains('leads', $tablesA);
        $this->assertContains('inventory_items', $tablesA);
        $this->assertContains('in_app_notifications', $tablesA);
        $this->assertContains('workflow_rules', $tablesA);
        $this->assertNotEmpty($indexesA);

        // Insert isolated record inside Company A's physical database/schema
        $manager->runForBusiness($bizA, function (): void {
            DB::connection('tenant')->table('expenses')->insert([
                'expense_number' => 'EXP-A-0001',
                'title' => 'Diesel for Lagos Generator',
                'category' => 'utilities',
                'amount_kobo' => 150_000_00,
                'expense_date' => '2026-11-24',
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // Company B's physical tables contain zero rows from Company A
        $manager->runForBusiness($bizB, function (): void {
            $this->assertSame(0, DB::connection('tenant')->table('expenses')->count());
        });

        // Company A retains its row when switched back
        $manager->runForBusiness($bizA, function (): void {
            $this->assertSame(1, DB::connection('tenant')->table('expenses')->count());
            $this->assertSame('EXP-A-0001', DB::connection('tenant')->table('expenses')->value('expense_number'));
        });
    }

    public function test_tenant_backup_restore_lifecycle_commands_and_module_toggle(): void
    {
        $owner = User::factory()->create();
        $res = $this->actingAs($owner)->postJson('/api/organizations', [
            'name' => 'Gamma Retail',
        ])->assertCreated();

        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        $manager = app(TenantDatabaseManager::class);

        Sanctum::actingAs($owner);

        // Toggle optional inventory module on
        $this->putJson('/api/modules', [
            'enabled_modules' => ['finance', 'crm', 'sales_orders', 'inventory', 'workforce', 'operations', 'documents', 'communications', 'workflows', 'bi'],
        ])->assertOk()->assertJsonFragment(['inventory']);

        // Insert data then create backup
        $manager->runForBusiness($business, function (): void {
            DB::connection('tenant')->table('departments')->insert([
                'name' => 'Finance Desk',
                'code' => 'FIN',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $backupRes = $this->postJson('/api/tenancy/backup', ['notes' => 'Pre-upgrade snapshot'])
            ->assertCreated();
        $backupId = $backupRes->json('backup.id');

        // Delete row from Company schema, then restore from snapshot
        $manager->runForBusiness($business, function (): void {
            DB::connection('tenant')->table('departments')->delete();
            $this->assertSame(0, DB::connection('tenant')->table('departments')->count());
        });

        $this->postJson("/api/tenancy/restore/{$backupId}")
            ->assertOk()
            ->assertJsonPath('restored_rows', 1);

        $manager->runForBusiness($business, function (): void {
            $this->assertSame('FIN', DB::connection('tenant')->table('departments')->value('code'));
        });

        // CLI lifecycle commands work cleanly
        $this->artisan('collectng:tenants-provision', ['--business' => $business->id])->assertSuccessful();
        $this->artisan('collectng:tenants-migrate', ['--business' => $business->id])->assertSuccessful();
        $this->artisan('collectng:tenants-drop', ['business_id' => $business->id, '--force' => true])->assertSuccessful();

        $this->assertSame('archived', $business->fresh()->status);
    }
}
