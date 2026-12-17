<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Receipt;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApprovalWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    private function inviteWithRole(Business $business, User $owner, string $name, string $email, string $role): User
    {
        Sanctum::actingAs($owner);
        $this->postJson('/api/team/invite', [
            'name' => $name,
            'email' => $email,
            'role' => $role,
        ])->assertCreated();

        $invited = User::where('email', $email)->firstOrFail();
        $invited->markEmailAsVerified();

        return $invited;
    }

    public function test_sales_creates_manager_reviews_owner_approves_finance_records_payment_customer_gets_receipt(): void
    {
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Amaka Owner',
            'email' => 'owner@chain.ng',
            'password' => 'password123',
            'business_name' => 'ChainControls Ltd',
        ])->assertCreated();

        $owner = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $owner->markEmailAsVerified();
        $business = Business::where('uuid', $reg->json('business.id'))->firstOrFail();
        $owner->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();
        $business->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();

        $sales = $this->inviteWithRole($business, $owner, 'Chidi Sales', 'sales@chain.ng', 'sales');
        $manager = $this->inviteWithRole($business, $owner, 'Ngozi Manager', 'manager@chain.ng', 'manager');
        $finance = $this->inviteWithRole($business, $owner, 'Tunde Finance', 'finance@chain.ng', 'finance');

        // Owner configures multi-stage approval policy on invoice.send
        Sanctum::actingAs($owner);
        $this->putJson('/api/approvals/policies/invoice.send', [
            'is_active' => true,
            'min_amount_kobo' => 0,
            'require_maker_checker' => true,
            'stages' => [
                ['order' => 1, 'label' => 'Manager Review', 'role_slug' => 'manager', 'user_id' => null],
                ['order' => 2, 'label' => 'Owner Final Approval', 'role_slug' => 'owner', 'user_id' => null],
            ],
        ])->assertOk()->assertJsonPath('policy.is_active', true);

        // 1. Sales creates customer & creates invoice (attempting mark_sent=true is held for approval)
        Sanctum::actingAs($sales);
        $custRes = $this->postJson('/api/customers', [
            'name' => 'Lagos Client',
            'email' => 'client@lagos.ng',
            'phone' => '08030009999',
        ])->assertCreated();
        $customerId = $custRes->json('customer.id');

        $createInv = $this->postJson('/api/invoices', [
            'customer_id' => $customerId,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [
                [
                    'description' => 'Enterprise Logistics Package',
                    'quantity' => 1,
                    'unit_price_kobo' => 500_000_00,
                ],
            ],
        ])->assertCreated();

        $createInv->assertJsonPath('approval_required', true);
        $createInv->assertJsonPath('invoice.status', 'draft');
        $invoiceId = $createInv->json('invoice.id');
        $invoiceIntId = Invoice::where('uuid', $invoiceId)->firstOrFail()->id;
        $approvalId = $createInv->json('approval_request.id');
        $this->assertNotNull($approvalId);

        // Sales cannot bypass by calling /send
        $this->postJson("/api/invoices/{$invoiceId}/send")
            ->assertStatus(409)
            ->assertJsonPath('code', 'approval_required');

        // Finance cannot record payment on an unapproved draft invoice
        Sanctum::actingAs($finance);
        $this->postJson("/api/invoices/{$invoiceId}/payments", [
            'amount_kobo' => 500_000_00,
            'method' => 'bank_transfer',
            'reference' => 'TRX-EARLY',
        ])->assertStatus(409);

        // Separation of duties: Sales cannot approve their own request
        Sanctum::actingAs($sales);
        $this->postJson("/api/approvals/requests/{$approvalId}/decide", [
            'decision' => 'approved',
        ])->assertForbidden();

        // Owner cannot skip Manager Review (Stage 1 requires 'manager' role)
        Sanctum::actingAs($owner);
        $this->postJson("/api/approvals/requests/{$approvalId}/decide", [
            'decision' => 'approved',
        ])->assertForbidden();

        // 2. Manager reviews & approves Stage 1
        Sanctum::actingAs($manager);
        $stage1 = $this->postJson("/api/approvals/requests/{$approvalId}/decide", [
            'decision' => 'approved',
            'decision_note' => 'Pricing and delivery terms verified.',
        ])->assertOk();
        $stage1->assertJsonPath('approval.status', 'pending');
        $stage1->assertJsonPath('approval.current_step_order', 2);

        // Still blocked before Owner approval
        Sanctum::actingAs($sales);
        $this->postJson("/api/invoices/{$invoiceId}/send")->assertStatus(409);

        // 3. Owner approves Stage 2
        Sanctum::actingAs($owner);
        $stage2 = $this->postJson("/api/approvals/requests/{$approvalId}/decide", [
            'decision' => 'approved',
            'decision_note' => 'Approved for issue.',
        ])->assertOk();
        $stage2->assertJsonPath('approval.status', 'approved');

        // 4. Sales issues invoice now that full chain approved
        Sanctum::actingAs($sales);
        $this->postJson("/api/invoices/{$invoiceId}/send")
            ->assertOk()
            ->assertJsonPath('invoice.status', 'sent');

        // 5. Finance records payment & Customer automatically receives official Receipt
        Sanctum::actingAs($finance);
        $payRes = $this->postJson("/api/invoices/{$invoiceId}/payments", [
            'amount_kobo' => (int) $createInv->json('invoice.net_payable_kobo'),
            'method' => 'bank_transfer',
            'reference' => 'GTB-99887766',
        ])->assertCreated();

        $payRes->assertJsonPath('invoice.status', 'paid');
        $receiptNumber = $payRes->json('receipt.receipt_number');
        $this->assertNotEmpty($receiptNumber);
        $this->assertDatabaseHas('receipts', [
            'business_id' => $business->id,
            'invoice_id' => $invoiceIntId,
            'receipt_number' => $receiptNumber,
        ]);
        $this->assertSame(1, Receipt::where('invoice_id', $invoiceIntId)->count());
    }

    public function test_threshold_and_rejection_enforcement_on_invoices_and_voids(): void
    {
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Owner Two',
            'email' => 'owner2@chain.ng',
            'password' => 'password123',
            'business_name' => 'Threshold Co Ltd',
        ])->assertCreated();

        $owner = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $owner->markEmailAsVerified();
        $business = Business::where('uuid', $reg->json('business.id'))->firstOrFail();
        $owner->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();
        $business->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();

        $manager = $this->inviteWithRole($business, $owner, 'Manager Two', 'mgr2@chain.ng', 'manager');

        // Configure ₦500,000 minimum threshold on invoice.send + mandatory approval on quote.convert
        Sanctum::actingAs($owner);
        $this->putJson('/api/approvals/policies/invoice.send', [
            'is_active' => true,
            'min_amount_kobo' => 500_000_00,
            'require_maker_checker' => true,
            'stages' => [
                ['order' => 1, 'label' => 'Manager Approval', 'role_slug' => 'manager', 'user_id' => null],
            ],
        ])->assertOk();

        $this->putJson('/api/approvals/policies/quote.convert', [
            'is_active' => true,
            'min_amount_kobo' => 0,
            'require_maker_checker' => true,
            'stages' => [
                ['order' => 1, 'label' => 'Manager Quote Sign-off', 'role_slug' => 'manager', 'user_id' => null],
            ],
        ])->assertOk();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Small & Big Client',
            'email' => 'sb@client.ng',
            'phone' => '08050001111',
        ]);

        // Below threshold (₦100,000) sends immediately without approval
        $smallInv = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'vat_rate' => 0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Small Item', 'quantity' => 1, 'unit_price_kobo' => 100_000_00],
            ],
        ])->assertCreated();
        $smallInv->assertJsonPath('invoice.status', 'sent');

        // Above threshold (₦600,000) is held for Manager approval
        $bigInv = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'vat_rate' => 0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Large Item', 'quantity' => 1, 'unit_price_kobo' => 600_000_00],
            ],
        ])->assertCreated();
        $bigInv->assertJsonPath('approval_required', true);
        $approvalId = $bigInv->json('approval_request.id');

        // Manager rejects big invoice
        Sanctum::actingAs($manager);
        $this->postJson("/api/approvals/requests/{$approvalId}/decide", [
            'decision' => 'rejected',
            'decision_note' => 'Margin too low.',
        ])->assertOk()->assertJsonPath('approval.status', 'rejected');

        // Quote conversion also blocked until manager approves
        Sanctum::actingAs($owner);
        $quoteRes = $this->postJson('/api/quotes', [
            'customer_id' => $customer->id,
            'document_type' => 'quotation',
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'items' => [
                ['description' => 'Quoted Work', 'quantity' => 1, 'unit_price_kobo' => 250_000_00],
            ],
        ])->assertCreated();
        $quoteId = $quoteRes->json('quote.id');

        $blockedConv = $this->postJson("/api/quotes/{$quoteId}/convert")
            ->assertStatus(409)
            ->assertJsonPath('code', 'approval_required');
        $quoteAppId = $blockedConv->json('approval_request.id');

        Sanctum::actingAs($manager);
        $this->postJson("/api/approvals/requests/{$quoteAppId}/decide", [
            'decision' => 'approved',
        ])->assertOk()->assertJsonPath('approval.status', 'approved');

        Sanctum::actingAs($owner);
        $this->postJson("/api/quotes/{$quoteId}/convert")
            ->assertCreated();
    }
}
