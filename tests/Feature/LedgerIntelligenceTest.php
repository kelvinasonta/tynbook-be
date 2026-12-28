<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Notifications\Models\InAppNotification;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Workspace\Models\Business;
use Tests\TestCase;

class LedgerIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspaceUser(string $email = 'owner@ledger.ng'): array
    {
        $user = User::factory()->create([
            'email' => $email,
            'email_verified_at' => now(),
        ]);

        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Ledger Corp',
            'plan' => 'business',
            'currency' => 'NGN',
        ]);
        $business->users()->attach($user->id, ['role' => 'owner', 'status' => 'active']);

        return [$user, $business];
    }

    public function test_shared_service_computes_snapshot_insights_risk_and_signals_directly(): void
    {
        [, $business] = $this->createWorkspaceUser();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Late Payer Ltd',
            'email' => 'ap@latepayer.ng',
            'phone' => '+2348011112222',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0101',
            'public_token' => 'tok-inv-0101',
            'status' => Invoice::STATUS_OVERDUE,
            'issue_date' => now()->subDays(45)->toDateString(),
            'due_date' => now()->subDays(35)->toDateString(),
            'subtotal_kobo' => 5000000,
            'total_kobo' => 5000000,
            'net_payable_kobo' => 5000000,
            'paid_kobo' => 0,
        ]);

        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'amount_kobo' => 1000000,
            'status' => Payment::STATUS_PENDING,
            'method' => 'bank_transfer',
            'paid_at' => now(),
        ]);

        /** @var LedgerIntelligenceService $service */
        $service = app(LedgerIntelligenceService::class);

        $snapshot = $service->getReceivablesSnapshot($business);
        $this->assertSame(1, $snapshot['open_invoices_count']);
        $this->assertSame(1, $snapshot['overdue_count']);
        $this->assertSame(5000000, $snapshot['overdue_kobo']);
        $this->assertSame(1, $snapshot['pending_verifications_count']);
        $this->assertCount(1, $snapshot['top_overdue']);
        $this->assertSame('escalate_followup', $snapshot['top_overdue'][0]['recommended_action']);

        $insights = $service->getProactiveInsights($business);
        $keys = array_column($insights, 'key');
        $this->assertContains('overdue_followups', $keys);
        $this->assertContains('pending_payment_verifications', $keys);

        $risk = $service->getCustomerRiskSummary($business, $customer->id);
        $this->assertSame('high_risk', $risk['risk_tier']);
        $this->assertSame(5000000, $risk['overdue_kobo']);
        $this->assertGreaterThanOrEqual(35, $risk['max_days_overdue']);

        $signals = $service->evaluateAutomationSignals($business);
        $events = array_column($signals, 'event');
        $this->assertContains('ledger.invoice_overdue', $events);
        $this->assertContains('ledger.payments_pending_verification', $events);
    }

    public function test_ledger_endpoints_work_directly_and_enforce_tenant_isolation(): void
    {
        [$user, $business] = $this->createWorkspaceUser('api@ledger.ng');
        [, $otherBusiness] = $this->createWorkspaceUser('other@ledger.ng');

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Healthy Client',
            'email' => 'client@healthy.ng',
            'phone' => '+2348022223333',
        ]);

        $otherCustomer = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Client',
            'email' => 'client@foreign.ng',
            'phone' => '+2348033334444',
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/ledger/insights')
            ->assertOk()
            ->assertJsonStructure(['snapshot', 'insights', 'signals']);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Organization-Id', $business->uuid)
            ->getJson("/api/ledger/customers/{$customer->uuid}/risk")
            ->assertOk()
            ->assertJsonPath('risk.risk_tier', 'healthy');

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Organization-Id', $business->uuid)
            ->getJson("/api/ledger/customers/{$otherCustomer->uuid}/risk")
            ->assertNotFound();
    }

    public function test_judith_uses_ledger_intelligence_for_proactive_briefing(): void
    {
        [$user, $business] = $this->createWorkspaceUser('judith@ledger.ng');

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Briefing Client',
            'email' => 'brief@client.ng',
            'phone' => '+2348044445555',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0202',
            'public_token' => 'tok-inv-0202',
            'status' => Invoice::STATUS_OVERDUE,
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'subtotal_kobo' => 2500000,
            'total_kobo' => 2500000,
            'net_payable_kobo' => 2500000,
            'paid_kobo' => 0,
        ]);

        $res = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'what needs attention',
            ])
            ->assertOk();

        $this->assertStringContainsString('overdue invoice', strtolower((string) $res->json('reply.text')));
    }

    public function test_morning_ledger_digest_command_dispatches_once_per_day(): void
    {
        [$user, $business] = $this->createWorkspaceUser('digest@ledger.ng');

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Digest Client',
            'email' => 'digest@client.ng',
            'phone' => '+2348055556666',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0303',
            'public_token' => 'tok-inv-0303',
            'status' => Invoice::STATUS_OVERDUE,
            'issue_date' => now()->subDays(15)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'subtotal_kobo' => 1500000,
            'total_kobo' => 1500000,
            'net_payable_kobo' => 1500000,
            'paid_kobo' => 0,
        ]);

        $this->artisan('workspace:morning-ledger-digest', [
            '--business_id' => $business->id,
        ])->assertSuccessful();

        $this->assertSame(
            1,
            InAppNotification::where('user_id', $user->id)
                ->where('type', 'ledger.morning_digest')
                ->count()
        );

        // Second run on the same day must not duplicate the notification
        $this->artisan('workspace:morning-ledger-digest', [
            '--business_id' => $business->id,
        ])->assertSuccessful();

        $this->assertSame(
            1,
            InAppNotification::where('user_id', $user->id)
                ->where('type', 'ledger.morning_digest')
                ->count()
        );
    }
}
