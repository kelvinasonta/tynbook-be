<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillsAndPayablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Business}
     */
    private function registerWorkspace(string $email, string $bizName): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Owner '.$bizName,
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        $user->forceFill([
            'plan' => 'business',
            'subscription_status' => 'active',
        ])->save();
        $business->forceFill([
            'plan' => 'business',
            'subscription_status' => 'active',
        ])->save();

        return [$user, $business->fresh()];
    }

    public function test_vendor_bill_edit_wht_reject_and_attachment_flow(): void
    {
        Storage::fake('local');
        [$user, $business] = $this->registerWorkspace('bills-owner@example.com', 'Bills Co');
        Sanctum::actingAs($user);
        $this->withHeader('X-Organization-Id', $business->uuid);

        $createRes = $this->postJson('/api/finance/expenses', [
            'entry_type' => 'bill',
            'title' => 'Q4 Packaging Stock',
            'category' => 'Suppliers & Inventory',
            'vendor_name' => 'Lagos Box Ltd',
            'reference' => 'SUP-9001',
            'amount_kobo' => 1000000,
            'tax_kobo' => 75000,
            'wht_kobo' => 50000,
            'wht_rate_bps' => 500,
            'expense_date' => '2026-11-26',
            'due_date' => '2026-12-10',
            'payment_method' => 'bank_transfer',
            'notes' => 'Initial draft',
        ])->assertCreated();

        $billId = (int) $createRes->json('expense.id');
        $this->assertStringStartsWith('BIL-', (string) $createRes->json('expense.expense_number'));
        $this->assertSame(50000, $createRes->json('expense.wht_kobo'));
        $this->assertSame(500, $createRes->json('expense.wht_rate_bps'));

        // Edit draft bill
        $this->patchJson("/api/finance/expenses/{$billId}", [
            'title' => 'Q4 Packaging Stock (Updated)',
            'amount_kobo' => 1200000,
            'wht_kobo' => 60000,
            'wht_rate_bps' => 500,
            'notes' => 'Updated invoice total',
        ])
            ->assertOk()
            ->assertJsonPath('expense.title', 'Q4 Packaging Stock (Updated)')
            ->assertJsonPath('expense.amount_kobo', 1200000)
            ->assertJsonPath('expense.wht_kobo', 60000);

        // Upload, download, and delete attachment
        $file = UploadedFile::fake()->create('vendor-invoice.pdf', 120, 'application/pdf');
        $this->post("/api/finance/expenses/{$billId}/attachment", ['file' => $file])
            ->assertOk()
            ->assertJsonPath('expense.attachment_name', 'vendor-invoice.pdf');

        $this->get("/api/finance/expenses/{$billId}/attachment")->assertOk();

        $this->deleteJson("/api/finance/expenses/{$billId}/attachment")
            ->assertOk()
            ->assertJsonPath('expense.attachment_name', null);

        // Reject then re-edit back to draft, then approve
        $this->postJson("/api/finance/expenses/{$billId}/decide", [
            'decision' => 'rejected',
            'decision_note' => 'Needs updated PO ref',
        ])
            ->assertOk()
            ->assertJsonPath('expense.status', 'rejected');

        $this->patchJson("/api/finance/expenses/{$billId}", [
            'reference' => 'SUP-9001-REV2',
        ])
            ->assertOk()
            ->assertJsonPath('expense.status', 'draft');

        $this->postJson("/api/finance/expenses/{$billId}/decide", [
            'decision' => 'approved',
        ])
            ->assertOk()
            ->assertJsonPath('expense.status', 'approved');

        // Approved bills cannot be edited
        $this->patchJson("/api/finance/expenses/{$billId}", [
            'title' => 'Should Fail',
        ])->assertStatus(422);
    }

    public function test_purchase_order_can_convert_to_vendor_bill_once(): void
    {
        [$user, $business] = $this->registerWorkspace('po-bill@example.com', 'PO Co');
        Sanctum::actingAs($user);
        $this->withHeader('X-Organization-Id', $business->uuid);

        $poId = app(TenantDatabaseManager::class)->runForBusiness($business, function () use ($user): int {
            $supplier = Supplier::create([
                'name' => 'Dangote Packaging',
                'payment_terms_days' => 30,
            ]);
            $warehouse = Warehouse::create([
                'name' => 'Main Warehouse',
                'code' => 'MAIN-01',
                'is_default' => true,
            ]);
            $po = PurchaseOrder::create([
                'po_number' => 'PO-0001',
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouse->id,
                'order_date' => '2026-11-26',
                'expected_date' => '2026-12-03',
                'status' => 'ordered',
                'total_kobo' => 450000,
                'created_by' => $user->id,
            ]);

            return $po->id;
        });

        $res = $this->postJson("/api/finance/bills/from-po/{$poId}")
            ->assertCreated()
            ->assertJsonPath('expense.entry_type', 'bill')
            ->assertJsonPath('expense.vendor_name', 'Dangote Packaging')
            ->assertJsonPath('expense.reference', 'PO-0001')
            ->assertJsonPath('expense.amount_kobo', 450000)
            ->assertJsonPath('expense.due_date', '2026-12-26');

        $this->assertNotNull($res->json('purchase_order.expense_id'));

        // Converting the same PO again is blocked
        $this->postJson("/api/finance/bills/from-po/{$poId}")->assertStatus(422);
    }

    public function test_draft_bills_are_private_to_creator_until_submitted(): void
    {
        [$owner, $business] = $this->registerWorkspace('draft-owner@example.com', 'Draft Co');

        $accountant = User::factory()->create([
            'email' => 'draft-accountant@example.com',
            'email_verified_at' => now(),
        ]);
        $business->users()->attach($accountant->id, [
            'role' => 'accountant',
            'status' => 'active',
        ]);

        // Accountant creates a draft bill
        Sanctum::actingAs($accountant);
        $this->withHeader('X-Organization-Id', $business->uuid);

        $createRes = $this->postJson('/api/finance/expenses', [
            'entry_type' => 'bill',
            'title' => 'Private Draft Bill',
            'category' => 'Rent & Utilities',
            'amount_kobo' => 50000,
            'expense_date' => '2026-11-26',
            'due_date' => '2026-12-10',
        ])->assertCreated();

        $billId = (int) $createRes->json('expense.id');

        // Accountant sees their own draft
        $this->getJson('/api/finance/expenses?entry_type=bill')
            ->assertOk()
            ->assertJsonCount(1, 'expenses');

        // Owner does NOT see Accountant's draft and cannot edit/decide/delete it
        Sanctum::actingAs($owner);
        $this->withHeader('X-Organization-Id', $business->uuid);

        $this->getJson('/api/finance/expenses?entry_type=bill')
            ->assertOk()
            ->assertJsonCount(0, 'expenses');

        $this->getJson('/api/finance/overview')
            ->assertOk()
            ->assertJsonCount(0, 'recent_expenses');

        $this->patchJson("/api/finance/expenses/{$billId}", ['title' => 'Snooped'])
            ->assertStatus(403);
        $this->postJson("/api/finance/expenses/{$billId}/decide", ['decision' => 'approved'])
            ->assertStatus(403);
        $this->deleteJson("/api/finance/expenses/{$billId}")
            ->assertStatus(403);

        // Accountant submits draft for approval -> Owner can now see and approve it
        Sanctum::actingAs($accountant);
        $this->withHeader('X-Organization-Id', $business->uuid);
        $this->patchJson("/api/finance/expenses/{$billId}", ['submit_for_approval' => true])
            ->assertOk()
            ->assertJsonPath('expense.status', 'pending_approval');

        Sanctum::actingAs($owner);
        $this->withHeader('X-Organization-Id', $business->uuid);
        $this->getJson('/api/finance/expenses?entry_type=bill')
            ->assertOk()
            ->assertJsonCount(1, 'expenses');
        $this->postJson("/api/finance/expenses/{$billId}/decide", ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('expense.status', 'approved');
    }
}
