<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminPlatformController;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\SupportTicket;
use Modules\Shared\Models\Tenant\ApprovalPolicy;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\ApprovalStep;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Crm\Services\CrmService;
use Modules\Workspace\Services\DashboardSummaryService;
use Modules\Finance\Services\FinanceOsService;
use Modules\Inventory\Services\InventoryService;
use Modules\Invoicing\Services\InvoiceQueryService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Services\DataExportService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class M4PerformanceAndMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private function createProvisionedOrg(User $owner, string $name = 'M4 Test Org', string $plan = 'business'): Business
    {
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'slug' => Business::generateUniqueSlug($name),
            'industry' => 'Technology',
            'plan' => $plan,
            'subscription_status' => 'active',
            'status' => 'active',
            'enabled_modules' => array_keys(config('modules.modules', [])),
        ]);

        $business->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);
        $owner->forceFill(['active_business_id' => $business->id])->save();

        return app(TenantDatabaseManager::class)->provision($business);
    }

    public function test_central_and_tenant_migrations_are_idempotent_and_100006_backfills_tenant_uuids(): void
    {
        $owner = User::factory()->create();
        $business = $this->createProvisionedOrg($owner, 'Idempotent Org');
        $tenancy = app(TenantDatabaseManager::class);

        // Central migrations run idempotently twice
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        // Tenant migrations run idempotently twice
        $this->assertSame(0, $tenancy->migrateTenant($business));
        $this->assertSame(0, $tenancy->migrateTenant($business));

        // Seed tenant rows with null UUIDs to prove 100006 operates on the tenant connection
        $tenancy->runForBusiness($business, function () use ($owner): void {
            DB::connection('tenant')->table('expenses')->insert([
                'uuid' => null,
                'expense_number' => 'EXP-NULL-1',
                'entry_type' => 'expense',
                'title' => 'Null UUID Expense',
                'category' => 'operations',
                'amount_kobo' => 50_000,
                'expense_date' => '2026-11-26',
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::connection('tenant')->table('leads')->insert([
                'uuid' => null,
                'name' => 'Null UUID Lead',
                'source' => 'direct',
                'stage' => 'new',
                'estimated_value_kobo' => 100_000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::connection('tenant')->table('approval_requests')->insert([
                'uuid' => null,
                'subject_type' => 'expense',
                'subject_id' => 1,
                'title' => 'Null UUID Approval',
                'amount_kobo' => 50_000,
                'status' => 'pending',
                'requested_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $migration100006 = require database_path('migrations/tenant/2026_11_26_100006_add_uuid_to_tenant_tables.php');
        $migration100007 = require database_path('migrations/tenant/2026_11_26_100007_add_bills_and_recurring_bills.php');
        $migration100008 = require database_path('migrations/tenant/2026_11_26_100008_add_tenant_performance_indexes.php');

        $tenancy->runForBusiness($business, function () use ($migration100006, $migration100007, $migration100008): void {
            $migration100006->up();
            $migration100007->up();
            $migration100008->up();
            // Run again for strict idempotency
            $migration100006->up();
            $migration100007->up();
            $migration100008->up();

            $expUuid = DB::connection('tenant')->table('expenses')->where('expense_number', 'EXP-NULL-1')->value('uuid');
            $leadUuid = DB::connection('tenant')->table('leads')->where('name', 'Null UUID Lead')->value('uuid');
            $appUuid = DB::connection('tenant')->table('approval_requests')->where('title', 'Null UUID Approval')->value('uuid');

            $this->assertTrue(Str::isUuid((string) $expUuid));
            $this->assertTrue(Str::isUuid((string) $leadUuid));
            $this->assertTrue(Str::isUuid((string) $appUuid));
            $this->assertTrue(Schema::connection('tenant')->hasIndex('expenses', 'expenses_uuid_unique'));
            $this->assertTrue(Schema::connection('tenant')->hasIndex('leads', 'leads_uuid_unique'));
            $this->assertTrue(Schema::connection('tenant')->hasIndex('approval_requests', 'approval_requests_uuid_unique'));
        });
    }

    public function test_central_and_tenant_performance_indexes_exist(): void
    {
        $owner = User::factory()->create();
        $business = $this->createProvisionedOrg($owner, 'Index Check Org');
        $tenancy = app(TenantDatabaseManager::class);

        $expectedCentral = [
            'customers' => ['idx_cust_biz_phone', 'idx_cust_biz_email', 'idx_cust_biz_deleted'],
            'invoices' => ['idx_inv_biz_type_issue', 'idx_inv_biz_type_status_due'],
            'payments' => ['idx_pay_biz_cust_stat_paid', 'idx_pay_biz_paid_at'],
            'chaser_logs' => ['idx_chaser_biz_sent_at'],
        ];

        foreach ($expectedCentral as $table => $indexNames) {
            $actualNames = collect(Schema::getIndexes($table))->pluck('name')->all();
            foreach ($indexNames as $name) {
                $this->assertContains($name, $actualNames, "Missing central index {$name} on {$table}");
            }
        }

        $tenantIndexes = collect($tenancy->listIndexes($business))
            ->groupBy('table')
            ->map(fn ($items) => $items->pluck('name')->all());

        $this->assertContains('tenant_exp_type_status_date_idx', $tenantIndexes->get('expenses', []));
        $this->assertContains('tenant_rec_bills_active_next_idx', $tenantIndexes->get('recurring_bills', []));
    }

    public function test_tenant_database_manager_connection_caching_and_multi_org_isolation(): void
    {
        $owner = User::factory()->create();
        $orgA = $this->createProvisionedOrg($owner, 'Cached Org A');
        $orgB = $this->createProvisionedOrg($owner, 'Cached Org B');
        $tenancy = app(TenantDatabaseManager::class);

        $tenancy->runForBusiness($orgA, function (): void {
            Expense::create([
                'expense_number' => 'EXP-A-001',
                'entry_type' => 'expense',
                'title' => 'Org A Generator Fuel',
                'category' => 'utilities',
                'amount_kobo' => 10_000,
                'expense_date' => '2026-11-26',
                'status' => Expense::STATUS_APPROVED,
            ]);
        });

        $tenancy->runForBusiness($orgB, function (): void {
            Expense::create([
                'expense_number' => 'EXP-B-001',
                'entry_type' => 'expense',
                'title' => 'Org B Office Rent',
                'category' => 'rent',
                'amount_kobo' => 20_000,
                'expense_date' => '2026-11-26',
                'status' => Expense::STATUS_APPROVED,
            ]);
        });

        // Repeated configureConnection for the same business reuses the open PDO instance (cache hit)
        $tenancy->configureConnection($orgA);
        $pdoFirst = DB::connection('tenant')->getPdo();
        $tenancy->configureConnection($orgA);
        $pdoSecond = DB::connection('tenant')->getPdo();
        $this->assertSame($pdoFirst, $pdoSecond);

        // Nested Org A -> Org B -> Org A restores previous tenant cleanly
        $tenancy->runForBusiness($orgA, function () use ($tenancy, $orgA, $orgB): void {
            $this->assertSame($orgA->id, TenantDatabaseManager::currentBusiness()?->id);
            $this->assertSame('EXP-A-001', Expense::value('expense_number'));

            $tenancy->runForBusiness($orgB, function () use ($orgB): void {
                $this->assertSame($orgB->id, TenantDatabaseManager::currentBusiness()?->id);
                $this->assertSame('EXP-B-001', Expense::value('expense_number'));
                $this->assertSame(1, Expense::count());
            });

            $this->assertSame($orgA->id, TenantDatabaseManager::currentBusiness()?->id);
            $this->assertSame('EXP-A-001', Expense::value('expense_number'));
            $this->assertSame(1, Expense::count());
        });

        // Dropping Org A resets cache cleanly and leaves Org B intact
        $tenancy->dropTenantSchema($orgA);
        $this->assertNull(TenantDatabaseManager::currentBusiness());
        $tenancy->runForBusiness($orgB, function (): void {
            $this->assertSame('EXP-B-001', Expense::value('expense_number'));
        });
    }

    public function test_escape_like_wildcard_safety_across_services_and_admin_controllers(): void
    {
        $this->assertSame('100\\%\\_a\\\\b', SecurityHelpers::escapeLike('100%_a\\b'));

        $admin = User::factory()->create([
            'name' => 'Platform Admin',
            'email' => 'admin@tynbook.ng',
            'is_super_admin' => true,
        ]);
        $owner = User::factory()->create([
            'name' => 'Alpha Owner',
            'email' => 'alpha@company.ng',
        ]);
        $business = $this->createProvisionedOrg($owner, 'Alpha Enterprises');
        $tenancy = app(TenantDatabaseManager::class);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Alpha Customer',
            'company_name' => 'Alpha Customer Ltd',
            'email' => 'buyer@alpha.ng',
            'phone' => '08012345678',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-ALPHA-001',
            'public_token' => Str::random(32),
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-10',
            'subtotal_kobo' => 100_000,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'status' => Invoice::STATUS_SENT,
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_QUOTATION,
            'invoice_number' => 'QUO-ALPHA-001',
            'public_token' => Str::random(32),
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-10',
            'subtotal_kobo' => 50_000,
            'total_kobo' => 50_000,
            'net_payable_kobo' => 50_000,
            'status' => Invoice::STATUS_DRAFT,
            'approval_status' => Invoice::APPROVAL_PENDING,
        ]);

        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 25_000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_CONFIRMED,
            'reference' => 'PAY-ALPHA-001',
            'payer_name' => 'Alpha Payer',
            'paid_at' => now(),
        ]);

        SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'plan' => 'business',
            'billing_period' => 'monthly',
            'amount_kobo' => 45_000_00,
            'reference' => 'SUB-ALPHA-001',
            'status' => SubscriptionPayment::STATUS_CONFIRMED,
            'paid_at' => now(),
        ]);

        SupportTicket::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'ticket_number' => 'TKT-ALPHA-01',
            'subject' => 'Alpha Support Request',
            'category' => 'billing',
            'priority' => 'normal',
            'status' => 'open',
        ]);

        AuditLog::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'action' => 'invoice.created',
            'subject_type' => Invoice::class,
            'subject_id' => $invoice->id,
            'ip_address' => '127.0.0.1',
        ]);

        $tenancy->runForBusiness($business, function (): void {
            Lead::create([
                'name' => 'Alpha Lead',
                'company_name' => 'Alpha Lead Co',
                'email' => 'lead@alpha.ng',
                'phone' => '08022223333',
            ]);
            Deal::create([
                'title' => 'Alpha Enterprise Deal',
                'notes' => 'Enterprise rollout',
            ]);
            $wh = Warehouse::create([
                'name' => 'Main Warehouse',
                'code' => 'WH-001',
                'is_default' => true,
            ]);
            Supplier::create([
                'name' => 'Alpha Supplier',
                'contact_name' => 'Supplier Rep',
            ]);
            InventoryItem::create([
                'warehouse_id' => $wh->id,
                'sku' => 'SKU-ALPHA-1',
                'name' => 'Alpha Widget',
                'quantity_on_hand' => 10,
                'reorder_level' => 2,
                'unit_cost_kobo' => 1000,
                'selling_price_kobo' => 1500,
            ]);
            CompanyDocument::create([
                'title' => 'Alpha Contract',
                'folder' => 'legal',
                'original_name' => 'alpha-contract.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 1234,
                'storage_path' => 'tenants/1/documents/alpha.pdf',
            ]);
            Expense::create([
                'expense_number' => 'EXP-ALPHA-1',
                'entry_type' => 'expense',
                'title' => 'Alpha Diesel',
                'category' => 'utilities',
                'amount_kobo' => 15_000,
                'expense_date' => '2026-11-26',
                'status' => Expense::STATUS_APPROVED,
            ]);
        });

        // Workspace endpoints with wildcard queries
        Sanctum::actingAs($owner);
        $orgHeaders = ['X-Organization-Id' => $business->uuid];

        $this->getJson('/api/invoices?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'invoices');
        $this->getJson('/api/quotes?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'quotes');
        $this->getJson('/api/payments?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'payments');
        if (\Nwidart\Modules\Facades\Module::isEnabled('Crm')) {
            $this->getJson('/api/crm/leads?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'leads');
            $this->getJson('/api/crm/deals?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'deals');
        }
        if (\Nwidart\Modules\Facades\Module::isEnabled('Inventory')) {
            $this->getJson('/api/inventory/suppliers?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'suppliers');
            $this->getJson('/api/inventory/items?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'items');
        }
        $this->getJson('/api/documents?search=%25', $orgHeaders)->assertOk()->assertJsonCount(0, 'documents');

        $tenancy->runForBusiness($business, function (): void {
            $finance = app(FinanceOsService::class);
            $this->assertSame(0, $finance->paginateExpenses('', '', '%', 20)->total());
            $this->assertSame(0, $finance->paginateIncome('', '', '%', 20)->total());
            $this->assertSame(0, $finance->paginateVirtualAccounts(TenantDatabaseManager::currentBusiness(), '', null, '%', 20)['paginator']->total());
            $this->assertSame(0, $finance->paginateBankTransactions('', '', '%', 20)->total());
        });

        // Super Admin endpoints with wildcard queries
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/companies?search=%25')->assertOk()->assertJsonCount(0, 'companies');
        $this->getJson('/api/admin/companies?industry=__________')->assertOk()->assertJsonCount(0, 'companies');
        $this->getJson('/api/admin/users?search=%25')->assertOk()->assertJsonCount(0, 'users');
        $this->getJson('/api/admin/transactions?search=%25')->assertOk()->assertJsonCount(0, 'unified_transactions');
        $this->getJson('/api/admin/support-tickets?search=%25')->assertOk()->assertJsonCount(0, 'tickets');
        $this->getJson('/api/admin/audit-logs?search=%25')->assertOk()->assertJsonCount(0, 'audit_logs');
        $this->getJson('/api/admin/audit-logs?action=_______________')->assertOk()->assertJsonCount(0, 'audit_logs');
    }

    public function test_query_counts_and_aggregation_parity_across_m4_services(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        $business = $this->createProvisionedOrg($owner, 'Aggregation Parity Org');
        $tenancy = app(TenantDatabaseManager::class);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Parity Customer',
            'phone' => '08099990000',
        ]);

        // 1. DashboardSummaryService: 4 aging buckets + early_discount & late_fee parity
        $today = now()->startOfDay();
        $invCurrent = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-PAR-1',
            'public_token' => Str::random(32),
            'issue_date' => $today->toDateString(),
            'due_date' => $today->copy()->addDays(5)->toDateString(),
            'subtotal_kobo' => 100_000,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'early_discount_kobo' => 10_000,
            'paid_kobo' => 20_000,
            'status' => Invoice::STATUS_PARTIAL,
        ]); // balance = 70_000

        $inv1To30 = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-PAR-2',
            'public_token' => Str::random(32),
            'issue_date' => $today->copy()->subDays(20)->toDateString(),
            'due_date' => $today->copy()->subDays(10)->toDateString(),
            'subtotal_kobo' => 50_000,
            'total_kobo' => 50_000,
            'net_payable_kobo' => 50_000,
            'late_fee_kobo' => 5_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_OVERDUE,
        ]); // balance = 55_000

        $inv31To60 = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-PAR-3',
            'public_token' => Str::random(32),
            'issue_date' => $today->copy()->subDays(50)->toDateString(),
            'due_date' => $today->copy()->subDays(45)->toDateString(),
            'subtotal_kobo' => 40_000,
            'total_kobo' => 40_000,
            'net_payable_kobo' => 40_000,
            'status' => Invoice::STATUS_OVERDUE,
        ]); // balance = 40_000

        $inv60Plus = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-PAR-4',
            'public_token' => Str::random(32),
            'issue_date' => $today->copy()->subDays(90)->toDateString(),
            'due_date' => $today->copy()->subDays(75)->toDateString(),
            'subtotal_kobo' => 30_000,
            'total_kobo' => 30_000,
            'net_payable_kobo' => 30_000,
            'status' => Invoice::STATUS_OVERDUE,
        ]); // balance = 30_000

        $confirmedPay = Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $invCurrent->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 20_000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_CONFIRMED,
            'reference' => 'PAY-PAR-1',
            'paid_at' => now(),
        ]);

        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $inv1To30->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 15_000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_PENDING,
            'reference' => 'PAY-PAR-PEND',
            'paid_at' => now(),
        ]);

        Receipt::create([
            'business_id' => $business->id,
            'payment_id' => $confirmedPay->id,
            'invoice_id' => $invCurrent->id,
            'customer_id' => $customer->id,
            'receipt_number' => 'RCT-PAR-001',
            'public_token' => Str::random(32),
            'amount_paid_kobo' => 20_000,
            'invoice_total_kobo' => 100_000,
            'invoice_paid_to_date_kobo' => 20_000,
            'outstanding_balance_kobo' => 70_000,
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'PAY-PAR-1',
            'paid_at' => now(),
            'issued_at' => now(),
        ]);

        $summary = app(DashboardSummaryService::class)->summary($business);
        $this->assertSame(195_000, $summary['metrics']['total_receivables_kobo']);
        $this->assertSame(125_000, $summary['metrics']['overdue_kobo']);
        $this->assertSame(4, $summary['metrics']['open_invoices_count']);
        $this->assertSame(1, $summary['metrics']['pending_verifications_count']);
        $this->assertSame(70_000, $summary['aging']['current_kobo']);
        $this->assertSame(55_000, $summary['aging']['days_1_30_kobo']);
        $this->assertSame(40_000, $summary['aging']['days_31_60_kobo']);
        $this->assertSame(30_000, $summary['aging']['days_60_plus_kobo']);

        // 2. QuoteQueryService::loadDetail on converted quote (previously failed on SQL balance_kobo column)
        $convertedQuote = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_QUOTATION,
            'invoice_number' => 'QUO-CONV-1',
            'public_token' => Str::random(32),
            'issue_date' => $today->toDateString(),
            'due_date' => $today->copy()->addDays(14)->toDateString(),
            'subtotal_kobo' => 100_000,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'status' => Invoice::STATUS_SENT,
            'approval_status' => Invoice::APPROVAL_CONVERTED,
            'converted_invoice_id' => $invCurrent->id,
        ]);

        Sanctum::actingAs($owner);
        $this->getJson("/api/quotes/{$convertedQuote->uuid}", ['X-Organization-Id' => $business->uuid])
            ->assertOk()
            ->assertJsonPath('quote.converted_invoice.balance_kobo', 70_000);

        // 3. ApprovalWorkflowService & InvoiceQueryService::loadDetailWithApprovals query counts
        $approvals = app(ApprovalWorkflowService::class);
        $approvals->seedDefaultPolicies($business);

        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        $approvals->seedDefaultPolicies($business);
        $seedSecondRunQueries = DB::connection('tenant')->getQueryLog();
        $this->assertLessThanOrEqual(2, count($seedSecondRunQueries));
        $insertQueries = collect($seedSecondRunQueries)
            ->pluck('query')
            ->filter(fn (string $sql) => str_starts_with(strtolower(ltrim($sql)), 'insert'));
        $this->assertCount(0, $insertQueries);

        // 0-approval invoice skips approval_policies query completely
        DB::connection('tenant')->flushQueryLog();
        app(InvoiceQueryService::class)->loadDetailWithApprovals($business, $invCurrent, $owner);
        $detailQueries = collect(DB::connection('tenant')->getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains($sql, 'approval_policies'));
        $this->assertCount(0, $detailQueries);

        // enrichRequests uses whereIn for policies (<= 1 query)
        $requests = $tenancy->runForBusiness($business, function () use ($owner, $invCurrent, $inv1To30) {
            $policies = ApprovalPolicy::take(2)->get();
            $r1 = ApprovalRequest::create([
                'policy_id' => $policies[0]->id,
                'action_key' => $policies[0]->action_key,
                'subject_type' => 'invoice',
                'subject_id' => $invCurrent->id,
                'title' => 'Req 1',
                'amount_kobo' => 70_000,
                'status' => 'pending',
                'current_step_order' => 1,
                'total_steps' => 1,
                'requested_by' => $owner->id,
            ]);
            ApprovalStep::create([
                'approval_request_id' => $r1->id,
                'step_order' => 1,
                'label' => 'Stage 1',
                'required_role_slug' => 'owner',
                'status' => 'pending',
            ]);
            $r2 = ApprovalRequest::create([
                'policy_id' => $policies[1]->id,
                'action_key' => $policies[1]->action_key,
                'subject_type' => 'invoice',
                'subject_id' => $inv1To30->id,
                'title' => 'Req 2',
                'amount_kobo' => 55_000,
                'status' => 'pending',
                'current_step_order' => 1,
                'total_steps' => 1,
                'requested_by' => $owner->id,
            ]);
            ApprovalStep::create([
                'approval_request_id' => $r2->id,
                'step_order' => 1,
                'label' => 'Stage 1',
                'required_role_slug' => 'owner',
                'status' => 'pending',
            ]);

            return ApprovalRequest::with('steps')->get();
        });

        DB::connection('tenant')->flushQueryLog();
        $enriched = $approvals->enrichRequests($business, $owner, $requests);
        $this->assertCount(2, $enriched);
        $policyQueries = collect(DB::connection('tenant')->getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains(strtolower($sql), 'from "approval_policies"') || str_contains(strtolower($sql), 'from approval_policies'));
        $this->assertLessThanOrEqual(1, $policyQueries->count());
        DB::connection('tenant')->disableQueryLog();

        // 4. DataExportService receipts.csv amount_paid_kobo & financial report balance parity
        $zipResponse = app(DataExportService::class)->exportFullArchiveZip($business, $owner, '127.0.0.1');
        $zipPath = $zipResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);
        $receiptsCsv = (string) $zip->getFromName('csv/receipts.csv');
        $financialCsv = (string) $zip->getFromName('csv/financial_statement.csv');
        $zip->close();
        @unlink($zipPath);

        $this->assertStringContainsString('RCT-PAR-001', $receiptsCsv);
        $this->assertStringContainsString('200.00', $receiptsCsv);
        $this->assertStringContainsString('"Outstanding Accounts Receivable",1950.00,NGN', $financialCsv);

        // 5. InventoryService::overview SQL aggregation parity
        $invOverview = $tenancy->runForBusiness($business, function () {
            $wh = Warehouse::create(['name' => 'Lagos Hub', 'code' => 'LAG-01', 'is_active' => true]);
            InventoryItem::create([
                'warehouse_id' => $wh->id,
                'sku' => 'SKU-1',
                'name' => 'Active Low',
                'quantity_on_hand' => 2.5,
                'reorder_level' => 5.0,
                'unit_cost_kobo' => 1000,
                'selling_price_kobo' => 1500,
                'is_active' => true,
            ]);
            InventoryItem::create([
                'warehouse_id' => $wh->id,
                'sku' => 'SKU-2',
                'name' => 'Active Healthy',
                'quantity_on_hand' => 10.0,
                'reorder_level' => 3.0,
                'unit_cost_kobo' => 2000,
                'selling_price_kobo' => 3000,
                'is_active' => true,
            ]);
            InventoryItem::create([
                'warehouse_id' => $wh->id,
                'sku' => 'SKU-3',
                'name' => 'Inactive Item',
                'quantity_on_hand' => 50.0,
                'reorder_level' => 10.0,
                'unit_cost_kobo' => 5000,
                'selling_price_kobo' => 8000,
                'is_active' => false,
            ]);

            return app(InventoryService::class)->overview();
        });

        $this->assertSame(2, $invOverview['summary']['total_skus']);
        $this->assertSame(3, $invOverview['summary']['all_skus_count']);
        $this->assertSame(12.5, $invOverview['summary']['total_stock_units']);
        $this->assertSame(22_500, $invOverview['summary']['total_cost_valuation_kobo']);
        $this->assertSame(33_750, $invOverview['summary']['total_retail_valuation_kobo']);
        $this->assertSame(1, $invOverview['summary']['low_stock_count']);

        // 6. CrmService::customerStatement SQL summary parity
        $statement = $tenancy->runForBusiness(
            $business,
            fn () => app(CrmService::class)->customerStatement($business, $customer)
        );
        $this->assertSame(220_000, $statement['summary']['total_invoiced_kobo']);
        $this->assertSame(20_000, $statement['summary']['total_paid_kobo']);
        $this->assertSame(4, $statement['summary']['invoices_count']);

        // 7. AdminDashboardController::analytics & AdminPlatformController::transactions consolidated queries
        SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'plan' => 'business',
            'billing_period' => 'monthly',
            'amount_kobo' => 45_000_00,
            'reference' => 'SUB-PAR-001',
            'status' => SubscriptionPayment::STATUS_CONFIRMED,
            'paid_at' => now(),
        ]);

        $adminRequest = Request::create('/api/admin/analytics', 'GET');
        $adminRequest->setUserResolver(fn () => $admin);

        $analyticsPayload = app(AdminDashboardController::class)->analytics($adminRequest)->getData(true);
        $this->assertSame(1, $analyticsPayload['metrics']['total_companies']);
        $this->assertSame(1, $analyticsPayload['metrics']['active_companies']);
        $this->assertSame(2, $analyticsPayload['metrics']['total_users']);
        $this->assertSame(220_000, $analyticsPayload['metrics']['invoice_gmv_kobo']);
        $this->assertSame(4, $analyticsPayload['metrics']['total_invoices_count']);
        $this->assertSame(20_000, $analyticsPayload['metrics']['confirmed_payments_kobo']);
        $this->assertSame(45_000_00, $analyticsPayload['metrics']['subscription_revenue_kobo']);

        $txPayload = app(AdminPlatformController::class)->transactions($adminRequest)->getData(true);
        $this->assertSame(45_000_00, $txPayload['summary']['subscription_confirmed_kobo']);
        $this->assertSame(20_000, $txPayload['summary']['invoice_payments_confirmed_kobo']);
        $this->assertSame(4_520_000, $txPayload['summary']['total_confirmed_volume_kobo']);
    }
}
