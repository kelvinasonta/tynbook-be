<?php

namespace Tests\Feature;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CreditLimitGuardrailTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $creditLimitMode = 'block'): array
    {
        $owner = User::factory()->create(['email' => 'owner@guardrail.ng']);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Meridian Credit Corp',
            'plan' => 'business',
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
            'credit_limit_mode' => $creditLimitMode,
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $ownerRole = $roles->resolveRole($business, 'owner');
        $financeRole = $roles->resolveRole($business, 'finance');
        $salesRole = $roles->resolveRole($business, 'sales');

        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        $finance = User::factory()->create(['email' => 'finance@guardrail.ng']);
        $business->users()->attach($finance->id, [
            'role' => 'finance',
            'role_id' => $financeRole?->id,
            'status' => 'active',
        ]);
        $finance->update(['active_business_id' => $business->id]);

        $sales = User::factory()->create(['email' => 'sales@guardrail.ng']);
        $business->users()->attach($sales->id, [
            'role' => 'sales',
            'role_id' => $salesRole?->id,
            'status' => 'active',
        ]);
        $sales->update(['active_business_id' => $business->id]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ibrahim Musa',
            'company_name' => 'Kano Distributors Ltd',
            'email' => 'ap@kanodist.ng',
            'phone' => '+2348034445566',
            'credit_limit_kobo' => 1_000_000_00, // ₦1,000,000.00
            'payment_terms_days' => 14,
        ]);

        return [$owner, $finance, $sales, $business, $customer];
    }

    public function test_exposure_calculation_and_configurable_warn_vs_block_modes(): void
    {
        [$owner, , $sales, $business, $customer] = $this->setupWorkspace('block');
        Sanctum::actingAs($sales);

        // First credit invoice: ₦600,000 (within ₦1,000,000 limit)
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Batch A Goods', 'quantity' => 1, 'unit_price_kobo' => 600_000_00]],
        ])->assertStatus(201);

        // Pre-flight credit check for ₦500,000 shows projected ₦1,100,000 (> ₦1,000,000 by ₦100,000)
        $this->postJson("/api/customers/{$customer->uuid}/credit-check", [
            'proposed_amount_kobo' => 500_000_00,
        ])->assertOk()
            ->assertJsonPath('credit_check.outstanding_exposure_kobo', 600_000_00)
            ->assertJsonPath('credit_check.projected_exposure_kobo', 1_100_000_00)
            ->assertJsonPath('credit_check.excess_kobo', 100_000_00)
            ->assertJsonPath('credit_check.exceeds_limit', true)
            ->assertJsonPath('can_override', false);

        // Under block mode, creating ₦500,000 invoice is blocked (422)
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Batch B Goods', 'quantity' => 1, 'unit_price_kobo' => 500_000_00]],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED');

        // Reconfiguring customer policy to 'warn' allows creation with clear warning + audit trail
        Sanctum::actingAs($owner);
        $this->putJson("/api/customers/{$customer->uuid}", [
            'name' => $customer->name,
            'phone' => $customer->phone,
            'credit_limit_kobo' => 1_000_000_00,
            'credit_limit_mode' => 'warn',
        ])->assertOk();

        Sanctum::actingAs($sales);
        $warnRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Batch B Goods', 'quantity' => 1, 'unit_price_kobo' => 500_000_00]],
        ])->assertStatus(201);

        $warnRes->assertJsonPath('credit_warning.exceeded', true)
            ->assertJsonPath('invoice.credit_limit_exceeded', true)
            ->assertJsonPath('invoice.credit_override_used', false);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.credit_limit_warning')
                ->exists()
        );
    }

    public function test_authorized_override_requires_permission_and_reason_and_prevents_bypass(): void
    {
        [, $finance, $sales, $business, $customer] = $this->setupWorkspace('block');

        // Create initial ₦700,000 exposure
        Sanctum::actingAs($sales);
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Base Stock', 'quantity' => 1, 'unit_price_kobo' => 700_000_00]],
        ])->assertStatus(201);

        // Unauthorized Sales user cannot pass credit_override=true -> 403 Forbidden
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'credit_override' => true,
            'credit_override_reason' => 'Attempting unauthorized bypass',
            'items' => [['description' => 'Excess Stock', 'quantity' => 1, 'unit_price_kobo' => 500_000_00]],
        ])->assertForbidden()
            ->assertJsonPath('code', 'CREDIT_OVERRIDE_FORBIDDEN');

        // Unauthorized Sales user cannot draft smaller chunks and send them to exceed limit:
        // Draft 1 = ₦200k (ok: 700+200 <= 1M), Draft 2 = ₦200k (ok: 700+200 <= 1M since draft 1 wasn't sent)
        $draft1 = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => false,
            'items' => [['description' => 'Draft Chunk 1', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ])->assertStatus(201)->json('invoice.id');

        $draft2 = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => false,
            'items' => [['description' => 'Draft Chunk 2', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ])->assertStatus(201)->json('invoice.id');

        $this->postJson("/api/invoices/{$draft1}/send")->assertOk(); // exposure now 900k
        $this->postJson("/api/invoices/{$draft2}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED'); // 900k + 200k > 1M blocked!

        // Authorized Finance user MUST provide a reason to override -> 422 without reason
        Sanctum::actingAs($finance);
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'credit_override' => true,
            'credit_override_reason' => '   ',
            'items' => [['description' => 'Excess Order', 'quantity' => 1, 'unit_price_kobo' => 400_000_00]],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'CREDIT_OVERRIDE_REASON_REQUIRED');

        // Finance user WITH reason succeeds and writes detailed audit log
        $overrideRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'credit_override' => true,
            'credit_override_reason' => 'Backed by Zenith bank guarantee #BG-9921',
            'items' => [['description' => 'Guaranteed Order', 'quantity' => 1, 'unit_price_kobo' => 400_000_00]],
        ])->assertStatus(201);

        $overrideRes->assertJsonPath('invoice.credit_override_used', true)
            ->assertJsonPath('invoice.credit_override_by', $finance->id)
            ->assertJsonPath('invoice.credit_override_reason', 'Backed by Zenith bank guarantee #BG-9921');

        $log = AuditLog::where('business_id', $business->id)
            ->where('action', 'invoice.credit_limit_overridden')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('Backed by Zenith bank guarantee #BG-9921', $log->metadata['reason']);
        $this->assertSame(1_300_000_00, $log->metadata['projected_exposure_kobo']);
    }

    public function test_owner_approval_workflow_holds_and_releases_or_voids_invoices(): void
    {
        [$owner, $finance, $sales, $business, $customer] = $this->setupWorkspace('owner_approval');

        // Existing exposure ₦800,000
        Sanctum::actingAs($sales);
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Initial Credit Supply', 'quantity' => 1, 'unit_price_kobo' => 800_000_00]],
        ])->assertStatus(201);

        // Even Finance cannot directly override when policy is owner_approval
        Sanctum::actingAs($finance);
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'credit_override' => true,
            'credit_override_reason' => 'Finance wants to skip owner',
            'items' => [['description' => 'Extra Goods', 'quantity' => 1, 'unit_price_kobo' => 400_000_00]],
        ])->assertForbidden()
            ->assertJsonPath('requires_owner_approval', true);

        // Submit invoice for Owner Approval
        $heldRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'request_owner_approval' => true,
            'credit_override_reason' => 'Strategic festive restock order',
            'items' => [['description' => 'Festive Restock', 'quantity' => 1, 'unit_price_kobo' => 400_000_00]],
        ])->assertStatus(201);

        $heldId = $heldRes->json('invoice.id');
        $heldRes->assertJsonPath('invoice.status', Invoice::STATUS_DRAFT)
            ->assertJsonPath('invoice.credit_approval_status', Invoice::CREDIT_PENDING);

        // Cannot send, email, or record payment while held
        $this->postJson("/api/invoices/{$heldId}/send")->assertStatus(422);
        $this->postJson("/api/invoices/{$heldId}/email", ['recipient_email' => 'ap@kanodist.ng'])->assertStatus(422);
        $this->postJson("/api/invoices/{$heldId}/payments", ['amount_kobo' => 100_000_00, 'method' => 'bank_transfer'])->assertStatus(422);

        // Non-owner cannot approve
        $this->postJson("/api/invoices/{$heldId}/credit-approve")->assertForbidden();

        // Owner approves -> transitions to SENT and records audit log
        Sanctum::actingAs($owner);
        $this->postJson("/api/invoices/{$heldId}/credit-approve", [
            'note' => 'Approved by MD against post-dated cheque.',
        ])->assertOk()
            ->assertJsonPath('invoice.status', Invoice::STATUS_SENT)
            ->assertJsonPath('invoice.credit_approval_status', Invoice::CREDIT_APPROVED)
            ->assertJsonPath('invoice.credit_approved_by', $owner->id);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.credit_limit_approved')
                ->exists()
        );

        // Submit a second request and have Owner reject it -> voided
        Sanctum::actingAs($sales);
        $held2Id = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'request_owner_approval' => true,
            'credit_override_reason' => 'Urgent add-on',
            'items' => [['description' => 'Extra', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ])->assertStatus(201)->json('invoice.id');

        Sanctum::actingAs($owner);
        $this->postJson("/api/invoices/{$held2Id}/credit-reject", [
            'reason' => 'Client must clear previous balance first.',
        ])->assertOk()
            ->assertJsonPath('invoice.status', Invoice::STATUS_VOID)
            ->assertJsonPath('invoice.credit_approval_status', Invoice::CREDIT_REJECTED);
    }

    public function test_quote_conversion_and_serialized_concurrency_respect_credit_limit(): void
    {
        [$owner, , $sales, $business, $customer] = $this->setupWorkspace('block');

        // Quote creation is allowed (proposals do not extend credit until conversion)
        Sanctum::actingAs($sales);
        $qId = $this->postJson('/api/quotes', [
            'customer_id' => $customer->id,
            'document_type' => 'quotation',
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-10',
            'items' => [['description' => 'Large Forklift Parts', 'quantity' => 1, 'unit_price_kobo' => 600_000_00]],
        ])->assertStatus(201)->json('quote.id');

        // Simulate serialized concurrent invoice creation under row lock:
        // First ₦600k succeeds; second ₦600k immediately throws CreditLimitException inside lockForUpdate()
        $invoiceService = app(InvoiceService::class);
        $invoiceService->create($business, $customer, [
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [['description' => 'Concurrent Invoice 1', 'quantity' => 1, 'unit_price_kobo' => 600_000_00]],
        ], $sales);

        $this->expectException(CreditLimitException::class);
        try {
            $invoiceService->create($business, $customer, [
                'issue_date' => '2026-11-24',
                'due_date' => '2026-12-08',
                'mark_sent' => true,
                'items' => [['description' => 'Concurrent Invoice 2', 'quantity' => 1, 'unit_price_kobo' => 600_000_00]],
            ], $sales);
        } finally {
            // Converting the ₦600k quote must also block under credit limit (total ₦1.2M > ₦1M)
            Sanctum::actingAs($owner);
            $this->postJson("/api/quotes/{$qId}/convert")
                ->assertStatus(422)
                ->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED');

            // Confirm quote remains unconverted
            $this->getJson("/api/quotes/{$qId}")
                ->assertOk()
                ->assertJsonPath('quote.converted_invoice_id', null);
        }
    }
}
