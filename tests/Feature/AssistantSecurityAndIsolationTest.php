<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Finance\Models\Expense;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Inventory\Copilot\Tools\GetInventoryAlertsTool;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\Warehouse;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Notifications\Services\NotificationResult;
use Modules\Notifications\Services\WhatsAppInboundRouter;
use Modules\Operations\Copilot\Tools\GetWorkspaceOperationsSummaryTool;
use Modules\Payments\Models\Payment;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\Role;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class AssistantSecurityAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspaceWithUser(string $roleSlug = 'owner', array $bizOverrides = []): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $owner = $roleSlug === 'owner' ? $user : User::factory()->create(['email_verified_at' => now()]);

        $business = Business::create([
            'name' => $bizOverrides['name'] ?? 'Shield Ops Ltd',
            'email' => 'ops@shield.ng',
            'owner_id' => $owner->id,
            'status' => 'active',
            'plan' => 'enterprise',
            'currency' => 'NGN',
            ...$bizOverrides,
        ]);

        app(TenantDatabaseManager::class)->ensureProvisioned($business);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);

        if ($roleSlug !== 'owner') {
            $ownerRole = $roles->resolveRole($business, 'owner');
            $business->users()->attach($owner->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
        }

        $targetRole = $roles->resolveRole($business, $roleSlug);
        $business->users()->attach($user->id, [
            'role' => $roleSlug,
            'role_id' => $targetRole?->id,
            'status' => 'active',
        ]);
        $user->update(['active_business_id' => $business->id, 'plan' => $business->plan]);

        return [$user, $business];
    }

    public function test_disabled_modules_are_completely_hidden_from_judith_and_unlock_when_enabled(): void
    {
        config()->set('services.ai.gemini.api_key', '');
        config()->set('services.ai.openai.api_key', '');
        config()->set('services.ai.deepseek.api_key', '');
        config()->set('features.copilot', true);
        config()->set('features.inventory', false);
        config()->set('features.finance', false);
        config()->set('features.projects', false);
        config()->set('features.notifications', false);
        config()->set('features.documents', false);

        [$owner, $business] = $this->createWorkspaceWithUser('owner', [
            'enabled_modules' => null,
        ]);

        app(TenantDatabaseManager::class)->runForBusiness($business, function (): void {
            $warehouse = Warehouse::create([
                'name' => 'Main Warehouse',
                'code' => 'WH-01',
                'is_default' => true,
                'is_active' => true,
            ]);

            InventoryItem::create([
                'warehouse_id' => $warehouse->id,
                'sku' => 'SKU-LOW-1',
                'name' => 'Hydraulic Pump',
                'quantity_on_hand' => 1,
                'reorder_level' => 5,
                'unit_cost_kobo' => 500000,
                'selling_price_kobo' => 750000,
                'is_active' => true,
            ]);
        });

        // Simulate Inventory module provider having registered its read tool in the container
        app(CopilotReadToolRegistry::class)->register(app(GetInventoryAlertsTool::class));

        Sanctum::actingAs($owner);
        $headers = ['X-Organization-Id' => $business->uuid];

        // 1. Disabled inventory must NOT run get_inventory_alerts or leak tool name
        $invRes = $this->postJson('/api/copilot/message', [
            'text' => 'Check low stock inventory alerts',
        ], $headers)->assertOk();
        $invText = strtolower((string) $invRes->json('reply.text'));
        $this->assertStringNotContainsString('get_inventory_alerts', $invText);
        $this->assertStringNotContainsString('hydraulic pump', $invText);
        $this->assertNotSame('advisory', $invRes->json('reply.structured_payload.kind'));

        // 2. Disabled finance must NOT say "Finance & Expenses module is not enabled" or list expenses
        $finRes = $this->postJson('/api/copilot/message', [
            'text' => 'expenses',
        ], $headers)->assertOk();
        $finText = strtolower((string) $finRes->json('reply.text'));
        $this->assertStringNotContainsString('is not enabled', $finText);
        $this->assertStringNotContainsString('`expenses`', $finText);

        // 3. Identity & thread payload must NOT list disabled features/modules
        $thread = $this->getJson('/api/copilot/session', $headers)->assertOk();
        $enabledModules = $thread->json('enabled_modules') ?? [];
        $this->assertNotContains('inventory', $enabledModules);
        $this->assertNotContains('finance', $enabledModules);
        $this->assertNotContains('notifications', $enabledModules);
        $this->assertNotContains('documents', $enabledModules);

        $idRes = $this->postJson('/api/copilot/message', [
            'text' => 'Who are you?',
        ], $headers)->assertOk();
        $idText = strtolower((string) $idRes->json('reply.text'));
        $this->assertStringNotContainsString('log expenses', $idText);
        $this->assertStringNotContainsString('inventory', $idText);

        // 4. MCP list_copilot_skills must exclude disabled finance skill
        $mcpDisabled = $this->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'list_copilot_skills', 'arguments' => []],
        ], $headers)->assertOk();
        $mcpSkillKeysDisabled = array_column(
            json_decode((string) $mcpDisabled->json('result.content.0.text'), true)['skills'] ?? [],
            'key'
        );
        $this->assertNotContains('finance', $mcpSkillKeysDisabled);

        // 5. Unlock inventory & finance globally and on workspace -> Judith gains access
        config()->set('features.inventory', true);
        config()->set('features.finance', true);
        $business->update(['enabled_modules' => ['finance', 'inventory']]);

        $invUnlocked = $this->postJson('/api/copilot/message', [
            'text' => 'Check low stock inventory alerts',
        ], $headers)->assertOk();
        $this->assertSame('advisory', $invUnlocked->json('reply.structured_payload.kind'));
        $this->assertStringContainsString('1 low-stock SKU', (string) $invUnlocked->json('reply.text'));

        $mcpUnlocked = $this->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'list_copilot_skills', 'arguments' => []],
        ], $headers)->assertOk();
        $mcpSkillKeysUnlocked = array_column(
            json_decode((string) $mcpUnlocked->json('result.content.0.text'), true)['skills'] ?? [],
            'key'
        );
        $this->assertContains('finance', $mcpSkillKeysUnlocked);
    }

    public function test_read_tools_respect_module_isolation_rbac_and_return_real_financial_pulse(): void
    {
        config()->set('features.copilot', true);
        config()->set('features.finance', true);
        config()->set('features.operations', true);
        config()->set('features.projects', false);
        config()->set('features.invoicing', true);
        config()->set('features.payments', true);
        config()->set('features.customers', true);

        [$owner, $business] = $this->createWorkspaceWithUser('owner', [
            'enabled_modules' => ['finance', 'operations'],
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Chiamaka Okafor',
            'company_name' => 'Chiamaka Ventures',
            'email' => 'ap@chiamaka.ng',
            'phone' => '+2348031112233',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-4401',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'subtotal_kobo' => 1000000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 1000000,
            'net_payable_kobo' => 1000000,
            'paid_kobo' => 600000,
            'status' => Invoice::STATUS_PARTIAL,
        ]);

        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 600000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_CONFIRMED,
            'paid_at' => now(),
        ]);

        app(TenantDatabaseManager::class)->runForBusiness($business, function (): void {
            Expense::create([
                'expense_number' => 'EXP-2026-0001',
                'entry_type' => 'expense',
                'title' => 'Generator Diesel',
                'category' => 'Utilities',
                'amount_kobo' => 200000,
                'expense_date' => now()->toDateString(),
                'status' => Expense::STATUS_PAID,
            ]);
        });

        // 1. GetFinancialPulseTool must report real non-zero figures (not empty kpis)
        $registry = app(CopilotReadToolRegistry::class);
        $pulseTool = $registry->find('get_financial_pulse');
        $this->assertNotNull($pulseTool);

        $ownerCtx = new CopilotContext(
            user: $owner,
            business: $business,
            channel: 'web',
            sessionUuid: 'test-sess-1',
            sessionState: CopilotContext::STATE_IDLE,
            sessionIntent: null,
            contextJson: [],
            permissions: ['expenses.view', 'reports.view', 'invoices.view', 'payments.view', 'operations.view'],
            enabledFeatures: config('features', []),
            enabledModules: ['finance', 'operations'],
        );

        $pulse = $pulseTool->execute($ownerCtx, []);
        $this->assertSame('₦10,000.00', $pulse['invoiced_billed_formatted']);
        $this->assertSame('₦6,000.00', $pulse['cash_collected_formatted']);
        $this->assertSame('₦2,000.00', $pulse['operating_expenses_formatted']);
        $this->assertSame('₦4,000.00', $pulse['net_cash_profit_formatted']);
        $this->assertSame('₦4,000.00', $pulse['open_receivables_formatted']);

        // 2. GetWorkspaceOperationsSummaryTool omits projects_by_status when projects is disabled
        $opsTool = app(GetWorkspaceOperationsSummaryTool::class);
        $opsSummary = $opsTool->execute($ownerCtx, []);
        $this->assertArrayNotHasKey('projects_by_status', $opsSummary);

        // 3. GetCustomerProfile360Tool must NOT expose invoices/payments to a user with only customers.view
        $custOnlyCtx = new CopilotContext(
            user: $owner,
            business: $business,
            channel: 'web',
            sessionUuid: 'test-sess-2',
            sessionState: CopilotContext::STATE_IDLE,
            sessionIntent: null,
            contextJson: [],
            permissions: ['customers.view'],
            enabledFeatures: config('features', []),
            enabledModules: ['finance', 'operations', 'customers', 'invoicing', 'payments'],
        );

        $profileTool = $registry->find('get_customer_profile_360');
        $this->assertNotNull($profileTool);
        $restrictedProfile = $profileTool->execute($custOnlyCtx, ['customer_name' => 'Chiamaka']);
        $this->assertTrue($restrictedProfile['found']);
        $this->assertArrayNotHasKey('invoice_count', $restrictedProfile);
        $this->assertArrayNotHasKey('balance_kobo', $restrictedProfile);
        $this->assertArrayNotHasKey('recent_payments', $restrictedProfile);

        // 4. LedgerIntelligenceService::getProactiveInsights with explicit [] permissions returns empty
        $insights = app(LedgerIntelligenceService::class)->getProactiveInsights($business, []);
        $this->assertSame([], $insights);
    }

    public function test_document_upload_rejects_unauthorized_member_and_whatsapp_blocks_cross_tenant_route(): void
    {
        config()->set('features.copilot', true);
        config()->set('features.invoicing', true);
        config()->set('features.finance', true);
        config()->set('features.notifications', true);

        // Member with zero invoice/expense creation rights
        [$viewer, $businessA] = $this->createWorkspaceWithUser('viewer', ['name' => 'Alpha Org']);
        [, $businessB] = $this->createWorkspaceWithUser('owner', ['name' => 'Beta Org']);

        $emptyRole = Role::create([
            'business_id' => $businessA->id,
            'name' => 'ReadOnly',
            'slug' => 'readonly-audit',
            'permissions' => ['customers.view'],
            'is_system' => false,
        ]);
        $businessA->users()->updateExistingPivot($viewer->id, ['role_id' => $emptyRole->id, 'role' => 'readonly-audit']);

        Sanctum::actingAs($viewer);
        $file = UploadedFile::fake()->image('lpo.jpg');

        // Document upload without invoices.create / quotes.create / expenses.create must return 403
        $this->withHeader('X-Organization-Id', $businessA->uuid)
            ->post('/api/copilot/message', ['document' => $file], ['Accept' => 'application/json'])
            ->assertStatus(403);

        // Cross-tenant WhatsApp route isolation check
        $viewer->update([
            'whatsapp_phone' => '+2348039001122',
            'whatsapp_verified_at' => now(),
            'whatsapp_active_business_id' => $businessA->id,
        ]);

        WhatsAppPhoneRoute::create([
            'business_id' => $businessB->id,
            'phone_number_id' => '999888777666',
            'is_platform_default' => false,
            'is_active' => true,
        ]);

        $sentBodies = [];
        $fakeMeta = $this->createMock(MetaCloudApiClient::class);
        $fakeMeta->method('sendText')
            ->willReturnCallback(function ($biz, $to, $body) use (&$sentBodies): NotificationResult {
                $sentBodies[] = $body;

                return new NotificationResult(true, 'meta', 'sent');
            });
        $this->app->instance(MetaCloudApiClient::class, $fakeMeta);

        app(WhatsAppInboundRouter::class)->routeInboundMessage('999888777666', [
            'from' => '2348039001122',
            'type' => 'text',
            'text' => ['body' => 'pending'],
        ]);

        $this->assertNotEmpty($sentBodies);
        $this->assertStringContainsString('No active', $sentBodies[0]);
        $this->assertDatabaseMissing('copilot_sessions', [
            'business_id' => $businessB->id,
            'user_id' => $viewer->id,
        ]);
    }
}
