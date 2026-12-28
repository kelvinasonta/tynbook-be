<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Assistant\Models\CopilotSession;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class AssistantIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspaceOwner(): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'name' => 'Zest & Co. Supply Ltd',
            'email' => 'ops@zest.ng',
            'owner_id' => $user->id,
            'status' => 'active',
            'plan' => 'growth',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($business);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $ownerRole = $roles->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);

        return [$user, $business];
    }

    public function test_pending_draft_does_not_trap_financial_or_navigation_questions(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        // Start a draft for an unknown customer (puts session into AWAITING_MISSING_FIELDS)
        $draftRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Invoice Unknown Corp 50,000 for consulting',
            ]);
        $draftRes->assertOk();
        $draftRes->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_MISSING_FIELDS);

        // Now ask an unrelated revenue question — Judith should escape the draft state and answer it
        $qRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'How much have I made?',
            ]);
        $qRes->assertOk();
        $qRes->assertJsonPath('reply.header', 'Revenue & Collections');
        $qRes->assertJsonPath('reply.structured_payload.kind', 'financial_summary');
    }

    public function test_top_debtors_customer_lookup_and_pronoun_memory_work(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Dangote Cement',
            'company_name' => 'Dangote Cement Plc',
            'email' => 'ap@dangote.example',
            'phone' => '+2348031234567',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0099',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(5)->toDateString(),
            'subtotal_kobo' => 20000000,
            'vat_rate' => 7.5,
            'vat_kobo' => 1500000,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 21500000,
            'net_payable_kobo' => 21500000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_OVERDUE,
        ]);

        // 1. Top debtors
        $debtorsRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Who owes me the most?',
            ]);
        $debtorsRes->assertOk();
        $debtorsRes->assertJsonPath('reply.header', 'Top Debtors');
        $this->assertStringContainsString('Dangote Cement Plc', (string) $debtorsRes->json('reply.text'));

        // 2. Specific customer lookup
        $custRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'How much does Dangote owe?',
            ]);
        $custRes->assertOk();
        $custRes->assertJsonPath('reply.header', 'Dangote Cement Plc');

        // 3. Follow-up pronoun resolution from conversation memory
        $pronounRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Check their balance again',
            ]);
        $pronounRes->assertOk();
        $pronounRes->assertJsonPath('reply.header', 'Dangote Cement Plc');

        // 4. Specific invoice lookup
        $invRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => "Status of {$invoice->invoice_number}",
            ]);
        $invRes->assertOk();
        $invRes->assertJsonPath('reply.header', "Invoice {$invoice->invoice_number}");

        // 5. Tax summary
        $taxRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'How much VAT this month?',
                'current_page' => "/org/{$business->uuid}/reports",
            ]);
        $taxRes->assertOk();
        $taxRes->assertJsonPath('reply.header', 'VAT & WHT Summary');
    }

    public function test_in_place_draft_editing_and_one_tap_support_ticket_handoff_work(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Logistics',
            'company_name' => 'Acme Logistics Ltd',
            'email' => 'ap@acme.example',
            'phone' => '+2348039998888',
        ]);

        // 1. Draft an invoice
        $draftRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Invoice Acme Logistics 10 units of consulting at 10,000, VAT 7.5%',
                'current_page' => "/org/{$business->uuid}/invoices",
            ]);
        $draftRes->assertOk();
        $draftRes->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_CONFIRMATION);

        // 2. Edit the draft in-place without cancelling
        $editRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Remove VAT and change quantity to 20',
            ]);
        $editRes->assertOk();
        $editRes->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_CONFIRMATION);
        $editRes->assertJsonPath('reply.structured_payload.net_payable_formatted', '₦200,000.00');

        // 3. One-tap Support Ticket creation from chat handoff
        $ticketRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'action_id' => 'copilot:assist:create_ticket',
                'action_label' => 'Create Support Ticket',
            ]);
        $ticketRes->assertOk();
        $this->assertStringStartsWith('Ticket ', (string) $ticketRes->json('reply.header'));
        $this->assertDatabaseHas('support_tickets', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'status' => 'open',
        ]);
    }

    public function test_autonomous_slot_filling_handles_natural_guided_invoicing_turns(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        // 1. User asks to be guided through making an invoice
        $step1 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'ask me question as we make an invoice',
            ]);
        $step1->assertOk();
        $step1->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_MISSING_FIELDS);
        $step1->assertJsonPath('reply.header', 'Step 1 · Choose Customer');

        // 2. User provides a brand-new customer name naturally
        $step2 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'lets make it for Adam Munzert',
            ]);
        $step2->assertOk();
        $step2->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_MISSING_FIELDS);
        $this->assertStringContainsString('Adam Munzert', (string) $step2->json('reply.text'));

        // 3. User provides phone number -> Judith moves on to ask for items
        $step3 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => '+2348031112222',
            ]);
        $step3->assertOk();
        $step3->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_MISSING_FIELDS);
        $this->assertSame('missing_items', CopilotSession::latest('id')->first()?->intent);

        // 4. User provides items -> Judith renders full confirmation preview
        $step4 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => '5 consulting hours at 20,000',
            ]);
        $step4->assertOk();
        $step4->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_CONFIRMATION);
        $step4->assertJsonPath('reply.structured_payload.customer_name', 'Adam Munzert');
    }

    public function test_autonomous_multi_hop_tool_calling_synthesizes_live_workspace_data(): void
    {
        config([
            'services.ai.provider' => 'gemini',
            'services.ai.gemini.api_key' => 'test-gemini-key',
            'services.ai.gemini.model' => 'gemini-3.5-flash-lite',
        ]);

        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Balogun Hardware',
            'email' => 'ap@balogun.example',
            'phone' => '+2348035550101',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0777',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->subDays(4)->toDateString(),
            'subtotal_kobo' => 15000000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 15000000,
            'net_payable_kobo' => 15000000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_OVERDUE,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode(['tool' => 'top_debtors', 'args' => []])]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'answer' => 'Chase Balogun Hardware first — INV-2026-0777 (₦150,000.00) is 4 days overdue.',
                            'topic_key' => null,
                            'nudge_invoice_number' => 'INV-2026-0777',
                            'needs_human' => false,
                            'follow_ups' => ['What is due this week?'],
                        ])]]],
                    ]],
                ], 200),
        ]);

        $res = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'text' => 'Compare my collections and advise on priority follow-up',
            ]);

        $res->assertOk();
        $this->assertStringContainsString('Balogun Hardware', (string) $res->json('reply.text'));
        $res->assertJsonPath('reply.buttons.0.title', 'Nudge INV-2026-0777');
    }

    public function test_web_sessions_are_isolated_per_organization_and_reset_does_not_leak(): void
    {
        [$user, $businessA] = $this->createWorkspaceOwner();
        $businessB = Business::create([
            'name' => 'Beta Holdings Ltd',
            'email' => 'ops@beta.ng',
            'owner_id' => $user->id,
            'status' => 'active',
            'plan' => 'growth',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($businessB);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($businessB);
        $ownerRoleB = $roles->resolveRole($businessB, 'owner');
        $businessB->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRoleB?->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);

        // 1. Send message in Org A
        $this->withHeader('X-Organization-Id', $businessA->uuid)
            ->postJson('/api/copilot/message', ['text' => 'How much have I made?'])
            ->assertOk();

        // 2. Send message in Org B and then reset Org B
        $this->withHeader('X-Organization-Id', $businessB->uuid)
            ->postJson('/api/copilot/message', ['text' => 'How much have I made?'])
            ->assertOk();
        $this->withHeader('X-Organization-Id', $businessB->uuid)
            ->deleteJson('/api/copilot/session')
            ->assertOk();

        // 3. Org A's thread must still have its messages intact!
        $threadA = $this->withHeader('X-Organization-Id', $businessA->uuid)
            ->getJson('/api/copilot/session')
            ->assertOk();
        $this->assertGreaterThanOrEqual(2, count((array) $threadA->json('messages')));

        // 4. Org B's thread is clean after reset
        $threadB = $this->withHeader('X-Organization-Id', $businessB->uuid)
            ->getJson('/api/copilot/session')
            ->assertOk();
        $this->assertCount(0, (array) $threadB->json('messages'));
    }

    public function test_copilot_feature_flag_disables_assistant_endpoints_and_exposes_flag(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        $this->getJson('/api/features')
            ->assertOk()
            ->assertJsonPath('features.copilot', true);

        config(['features.copilot' => false]);

        $this->getJson('/api/features')
            ->assertOk()
            ->assertJsonPath('features.copilot', false);

        $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/copilot/session')
            ->assertStatus(403);

        $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'pending'])
            ->assertStatus(403);

        $this->withHeader('X-Organization-Id', $business->uuid)
            ->deleteJson('/api/copilot/session')
            ->assertStatus(403);
    }

    public function test_restricted_team_member_cannot_create_or_view_invoices_or_see_invoice_prompts(): void
    {
        [$owner, $business] = $this->createWorkspaceOwner();
        $viewer = User::factory()->create(['email_verified_at' => now()]);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);

        $supportRole = $business->roles()->create([
            'name' => 'Support Only',
            'slug' => 'support_only',
            'permissions' => ['customers.view'],
            'is_system' => false,
        ]);
        $business->users()->attach($viewer->id, [
            'role' => 'support_only',
            'role_id' => $supportRole->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($viewer);

        // 1. Session payload exposes restricted permissions (no invoices.create / invoices.view)
        $sessionRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/copilot/session')
            ->assertOk();
        $perms = (array) $sessionRes->json('permissions');
        $this->assertNotContains('invoices.create', $perms);
        $this->assertNotContains('invoices.view', $perms);

        // 2. Trying to create an invoice is blocked
        $createRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'Invoice Dangote 50,000 for consulting'])
            ->assertOk();
        $this->assertStringContainsString('invoices.create', (string) $createRes->json('reply.text'));

        // 3. Trying to view pending invoices is blocked
        $pendingRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'pending'])
            ->assertOk();
        $this->assertStringContainsString('permission', strtolower((string) $pendingRes->json('reply.text')));

        // 4. Menu does not advertise invoice creation examples to this restricted member
        $menuRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'menu'])
            ->assertOk();
        $this->assertStringNotContainsString('Invoice Dangote Ltd', (string) $menuRes->json('reply.text'));
    }

    public function test_list_recent_invoices_and_clicking_recent_customer_work(): void
    {
        [$user, $business] = $this->createWorkspaceOwner();
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Layton Rusch',
            'email' => 'layton@zaha.in',
            'phone' => '+2348035550909',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0888',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 5000000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 5000000,
            'net_payable_kobo' => 5000000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        // 1. "List recent invoices" lists invoices instead of starting invoice creation
        $listRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'List recent invoices'])
            ->assertOk();
        $listRes->assertJsonPath('reply.header', 'Recent Invoices');
        $this->assertStringContainsString('INV-2026-0888', (string) $listRes->json('reply.text'));

        // 2. Guided invoice creation shows Recent Customers, and clicking one advances to items (not expired!)
        $step1 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'make an invoice'])
            ->assertOk();
        $step1->assertJsonPath('reply.header', 'Step 1 · Choose Customer');
        $actionId = (string) $step1->json('reply.list_items.0.id');
        $this->assertStringStartsWith('copilot:select_customer:', $actionId);

        $step2 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', [
                'action_id' => $actionId,
                'action_label' => 'Layton Rusch',
            ])
            ->assertOk();
        $this->assertStringNotContainsString('expired', strtolower((string) $step2->json('reply.text')));
        $this->assertSame('missing_items', CopilotSession::latest('id')->first()?->intent);
    }
}
