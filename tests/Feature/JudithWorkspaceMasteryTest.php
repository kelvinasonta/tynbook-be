<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Assistant\Data\CopilotInputData;
use Modules\Assistant\Models\AssistantWorkspaceMemory;
use Modules\Assistant\Models\CopilotSession;
use Modules\Assistant\Services\CopilotOrchestratorService;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class JudithWorkspaceMasteryTest extends TestCase
{
    use RefreshDatabase;

    private function createBusiness(User $owner, string $name, string $slug, string $currency = 'NGN'): Business
    {
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'slug' => $slug,
            'currency' => $currency,
            'vat_registered' => false,
            'default_vat_rate' => 0,
            'wht_agent' => false,
            'default_wht_rate' => 0,
            'plan' => 'business',
            'status' => 'active',
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $roles->resolveRole($business, 'owner')?->id,
        ]);

        app(TenantDatabaseManager::class)->ensureProvisioned($business);

        return $business;
    }

    public function test_cross_workspace_session_memory_and_customer_isolation(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $businessA = $this->createBusiness($owner, 'Alpha Supplies', 'alpha-supplies', 'NGN');
        $businessB = $this->createBusiness($owner, 'Beta Logistics', 'beta-logistics', 'USD');

        $custA = Customer::create([
            'business_id' => $businessA->id,
            'name' => 'Dangote Cement',
            'company_name' => 'Dangote Cement Plc',
            'phone' => '08030000011',
        ]);
        $invA = app(InvoiceService::class)->create($businessA, $custA, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Bulk Cement', 'quantity' => 1, 'unit_price_kobo' => 500_000]],
        ], $owner);
        app(InvoiceService::class)->recordPayment($invA, [
            'amount_kobo' => 500_000,
            'method' => 'bank_transfer',
            'reference' => 'ALPHA-PAY-1',
        ], Payment::STATUS_CONFIRMED);

        config(['services.ai.provider' => 'local']);
        $orchestrator = app(CopilotOrchestratorService::class);
        $channelId = '+2348030000000:100200300';

        // Set preference in Business A
        $resA = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WHATSAPP,
            channelIdentifier: $channelId,
            user: $owner,
            business: $businessA,
            text: 'use formal tone',
        ));

        // Ask Business B for top customer & check its session & memory are completely isolated
        $resB = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WHATSAPP,
            channelIdentifier: $channelId,
            user: $owner,
            business: $businessB,
            text: 'Who is my best customer?',
        ));

        $this->assertNotSame($resA->sessionUuid, $resB->sessionUuid);
        $this->assertStringNotContainsString('Dangote', $resB->text);
        $this->assertStringContainsString('Beta Logistics', $resB->text);

        // Tenant memory in Business B must NOT contain Business A's 'formal' tone preference
        $prefsB = app(TenantDatabaseManager::class)->runForBusiness($businessB, function (): ?array {
            return AssistantWorkspaceMemory::where('key', 'workspace_preferences')->first()?->value;
        });
        $this->assertNull($prefsB);
    }

    public function test_rbac_enforcement_blocks_unauthorized_staff_from_financial_and_team_tools(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $staff = User::factory()->create(['email_verified_at' => now()]);
        $business = $this->createBusiness($owner, 'RBAC Shield Ltd', 'rbac-shield-ltd');

        $roles = app(RoleService::class);
        $staffRole = $roles->resolveRole($business, 'staff');
        $business->users()->attach($staff->id, [
            'role' => 'staff',
            'role_id' => $staffRole?->id,
        ]);

        config(['services.ai.provider' => 'local']);
        $orchestrator = app(CopilotOrchestratorService::class);

        $res = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$staff->id}:biz:{$business->id}",
            user: $staff,
            business: $business,
            text: 'Show me the financial pulse and cashflow',
        ));

        $this->assertStringContainsString('do not have permission', strtolower($res->text));

        $audit = AuditLog::where('business_id', $business->id)
            ->where('user_id', $staff->id)
            ->where('action', 'copilot.tool_called')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('get_financial_pulse', $audit->metadata['tool_name'] ?? null);
        $this->assertSame('forbidden', $audit->metadata['outcome'] ?? null);
    }

    public function test_advisory_best_customer_returns_exact_database_numbers_and_logs_audit(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = $this->createBusiness($owner, 'Zest Supplies', 'zest-supplies', 'NGN');

        $custTop = Customer::create([
            'business_id' => $business->id,
            'name' => 'Zenith Foods',
            'company_name' => 'Zenith Foods Ltd',
            'phone' => '08031112222',
        ]);
        $custSecond = Customer::create([
            'business_id' => $business->id,
            'name' => 'Kano Traders',
            'company_name' => 'Kano Traders Ltd',
            'phone' => '08033334444',
        ]);

        $inv1 = app(InvoiceService::class)->create($business, $custTop, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Supply A', 'quantity' => 1, 'unit_price_kobo' => 25_000_000]],
        ], $owner);
        app(InvoiceService::class)->recordPayment($inv1, [
            'amount_kobo' => 25_000_000,
            'method' => 'bank_transfer',
            'reference' => 'ZEST-PAY-1',
        ], Payment::STATUS_CONFIRMED);

        $inv2 = app(InvoiceService::class)->create($business, $custSecond, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Supply B', 'quantity' => 1, 'unit_price_kobo' => 5_000_000]],
        ], $owner);
        app(InvoiceService::class)->recordPayment($inv2, [
            'amount_kobo' => 5_000_000,
            'method' => 'bank_transfer',
            'reference' => 'ZEST-PAY-2',
        ], Payment::STATUS_CONFIRMED);

        config(['services.ai.provider' => 'local']);
        $orchestrator = app(CopilotOrchestratorService::class);

        $res = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$owner->id}:biz:{$business->id}",
            user: $owner,
            business: $business,
            text: 'Go through my invoices and suggest who my perfect customer is for a holiday appreciation gift',
        ));

        $this->assertStringContainsString('Zenith Foods Ltd', $res->text);
        $this->assertStringContainsString('250,000.00', $res->text);

        $audit = AuditLog::where('business_id', $business->id)
            ->where('action', 'copilot.tool_called')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('get_top_customers', $audit->metadata['tool_name'] ?? null);
        $this->assertSame('success', $audit->metadata['outcome'] ?? null);
        $this->assertArrayHasKey('latency_ms', $audit->metadata);
    }
}
