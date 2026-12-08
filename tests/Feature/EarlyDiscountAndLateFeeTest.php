<?php

namespace Tests\Feature;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Receipt;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EarlyDiscountAndLateFeeTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(array $bizOverrides = []): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Zuma Industrial Supply Ltd',
            'email' => 'accounts@zumaindustrial.ng',
            'phone' => '+2348097776655',
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
            'early_discount_enabled' => false,
            'early_discount_rate' => 0,
            'early_discount_days' => 0,
            'late_fee_enabled' => false,
            'late_fee_type' => 'percent',
            'late_fee_value' => 0,
            'late_fee_fixed_kobo' => 0,
            'late_fee_grace_days' => 0,
            'late_fee_max_kobo' => null,
            ...$bizOverrides,
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ibrahim Bello',
            'company_name' => 'Kano Steel Works',
            'email' => 'ap@kanosteel.ng',
            'phone' => '08034445566',
        ]);

        return [$owner, $business, $customer];
    }

    public function test_org_default_payment_terms_apply_only_to_new_invoices_and_do_not_mutate_existing(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Existing issued invoice created before org payment terms are configured
        $existingRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Steel Beams', 'quantity' => 1, 'unit_price_kobo' => 500_000_00],
            ],
        ])->assertStatus(201);

        $existingId = $existingRes->json('invoice.id');
        $existingRes->assertJsonPath('invoice.early_discount_enabled', false)
            ->assertJsonPath('invoice.late_fee_enabled', false);

        // Update org defaults via PUT /api/settings/payment-terms
        $this->putJson('/api/settings/payment-terms', [
            'early_discount_enabled' => true,
            'early_discount_rate' => 5.0,
            'early_discount_days' => 7,
            'late_fee_enabled' => true,
            'late_fee_type' => 'percent',
            'late_fee_value' => 10.0,
            'late_fee_grace_days' => 3,
            'late_fee_max_kobo' => 50_000_00,
        ])->assertOk()
            ->assertJsonPath('business.early_discount_enabled', true)
            ->assertJsonPath('business.late_fee_enabled', true)
            ->assertJsonPath('business.late_fee_max_kobo', 50_000_00);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'business.payment_terms_updated')
                ->exists()
        );

        // Existing issued invoice must remain untouched
        $existingFresh = Invoice::where('uuid', $existingId)->firstOrFail();
        $this->assertFalse($existingFresh->early_discount_enabled);
        $this->assertFalse($existingFresh->late_fee_enabled);
        $this->assertNull($existingFresh->early_discount_deadline);

        // New invoice inherits updated org default payment terms
        $newRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Galvanized Sheets', 'quantity' => 1, 'unit_price_kobo' => 1_000_000_00],
            ],
        ])->assertStatus(201);

        $newRes->assertJsonPath('invoice.early_discount_enabled', true)
            ->assertJsonPath('invoice.early_discount_rate', 5)
            ->assertJsonPath('invoice.early_discount_days', 7)
            ->assertJsonPath('invoice.early_discount_deadline', '2026-12-01')
            ->assertJsonPath('invoice.late_fee_enabled', true)
            ->assertJsonPath('invoice.late_fee_type', 'percent')
            ->assertJsonPath('invoice.late_fee_value', 10)
            ->assertJsonPath('invoice.late_fee_grace_days', 3)
            ->assertJsonPath('invoice.late_fee_max_kobo', 50_000_00);
    }

    public function test_patch_payment_terms_succeeds_on_draft_and_returns_422_on_issued_invoices(): void
    {
        Mail::fake();
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Draft invoice can have terms modified
        $draftId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'mark_sent' => false,
            'items' => [
                ['description' => 'Draft Fabrication', 'quantity' => 1, 'unit_price_kobo' => 300_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $this->patchJson("/api/invoices/{$draftId}/payment-terms", [
            'early_discount_enabled' => true,
            'early_discount_rate' => 3.5,
            'early_discount_days' => 5,
            'late_fee_enabled' => true,
            'late_fee_type' => 'fixed',
            'late_fee_fixed_kobo' => 25_000_00,
            'late_fee_grace_days' => 4,
        ])->assertOk()
            ->assertJsonPath('invoice.early_discount_enabled', true)
            ->assertJsonPath('invoice.early_discount_rate', 3.5)
            ->assertJsonPath('invoice.early_discount_deadline', '2026-11-29')
            ->assertJsonPath('invoice.late_fee_enabled', true)
            ->assertJsonPath('invoice.late_fee_type', 'fixed')
            ->assertJsonPath('invoice.late_fee_fixed_kobo', 25_000_00);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.payment_terms_updated')
                ->where('subject_id', Invoice::where('uuid', $draftId)->value('id'))
                ->exists()
        );

        // Issued ('sent'), 'partial', and 'overdue' invoices must reject PATCH /payment-terms with 422
        $sentInv = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'mark_sent' => true,
            'items' => [['description' => 'Sent Item', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ], $owner);

        $this->patchJson("/api/invoices/{$sentInv->uuid}/payment-terms", [
            'early_discount_enabled' => true,
            'early_discount_rate' => 10,
            'early_discount_days' => 5,
        ])->assertStatus(422);

        // Partial invoice -> 422
        $this->postJson("/api/invoices/{$sentInv->uuid}/payments", [
            'amount_kobo' => 50_000_00,
            'method' => 'bank_transfer',
            'reference' => 'PART-1',
        ])->assertStatus(201);
        $this->assertSame(Invoice::STATUS_PARTIAL, $sentInv->fresh()->status);

        $this->patchJson("/api/invoices/{$sentInv->uuid}/payment-terms", [
            'late_fee_enabled' => true,
            'late_fee_type' => 'fixed',
            'late_fee_fixed_kobo' => 10_000_00,
        ])->assertStatus(422);

        // Overdue invoice -> 422
        $overdueInv = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Overdue Item', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ], $owner);
        $overdueInv->update(['status' => Invoice::STATUS_OVERDUE]);

        $this->patchJson("/api/invoices/{$overdueInv->uuid}/payment-terms", [
            'late_fee_enabled' => true,
            'late_fee_type' => 'percent',
            'late_fee_value' => 5,
        ])->assertStatus(422);
    }

    public function test_early_payment_discount_applied_before_deadline_and_not_after_deadline(): void
    {
        Mail::fake();
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Invoice A: ₦1,000,000 net payable, 5% early discount (₦50,000) within 10 days (deadline 2026-11-30)
        $invAId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'mark_sent' => true,
            'early_discount_enabled' => true,
            'early_discount_rate' => 5.0,
            'early_discount_days' => 10,
            'items' => [
                ['description' => 'Industrial Generator', 'quantity' => 1, 'unit_price_kobo' => 1_000_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        // Pay ₦950,000 on 2026-11-25 (on/before 2026-11-30 deadline)
        $payARes = $this->postJson("/api/invoices/{$invAId}/payments", [
            'amount_kobo' => 950_000_00,
            'method' => 'bank_transfer',
            'reference' => 'EARLY-OK-01',
            'paid_at' => '2026-11-25 14:30:00',
        ])->assertStatus(201);

        $payARes->assertJsonPath('invoice.status', Invoice::STATUS_PAID)
            ->assertJsonPath('invoice.early_discount_kobo', 50_000_00)
            ->assertJsonPath('invoice.effective_payable_kobo', 950_000_00)
            ->assertJsonPath('invoice.paid_kobo', 950_000_00)
            ->assertJsonPath('invoice.balance_kobo', 0)
            ->assertJsonPath('receipt.outstanding_balance_kobo', 0);

        $receiptA = Receipt::where('uuid', $payARes->json('receipt.id'))->firstOrFail();
        $this->assertSame(0, $receiptA->outstanding_balance_kobo);
        $this->assertSame(950_000_00, $receiptA->invoice_total_kobo);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.early_discount_applied')
                ->where('subject_id', Invoice::where('uuid', $invAId)->value('id'))
                ->exists()
        );

        // Invoice B: identical terms, but payment arrives AFTER 2026-11-30 deadline (on 2026-12-02)
        $invBId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'mark_sent' => true,
            'early_discount_enabled' => true,
            'early_discount_rate' => 5.0,
            'early_discount_days' => 10,
            'items' => [
                ['description' => 'Backup Transformer', 'quantity' => 1, 'unit_price_kobo' => 1_000_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $payBRes = $this->postJson("/api/invoices/{$invBId}/payments", [
            'amount_kobo' => 950_000_00,
            'method' => 'bank_transfer',
            'reference' => 'LATE-NO-DISC-02',
            'paid_at' => '2026-12-02 09:00:00',
        ])->assertStatus(201);

        $payBRes->assertJsonPath('invoice.status', Invoice::STATUS_PARTIAL)
            ->assertJsonPath('invoice.early_discount_kobo', 0)
            ->assertJsonPath('invoice.effective_payable_kobo', 1_000_000_00)
            ->assertJsonPath('invoice.balance_kobo', 50_000_00)
            ->assertJsonPath('receipt.outstanding_balance_kobo', 50_000_00);

        $this->assertFalse(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.early_discount_applied')
                ->where('subject_id', $invBId)
                ->exists()
        );
    }

    public function test_overdue_late_fee_respects_grace_period_cap_blocks_duplicates_and_runs_via_artisan(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Invoice 1: Past due by 2 days, grace period is 3 days -> still inside grace period!
        $withinGraceId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->subDays(16)->toDateString(),
            'due_date' => now()->subDays(2)->toDateString(),
            'mark_sent' => true,
            'late_fee_enabled' => true,
            'late_fee_type' => 'fixed',
            'late_fee_fixed_kobo' => 10_000_00,
            'late_fee_grace_days' => 3,
            'items' => [
                ['description' => 'Within Grace Supplies', 'quantity' => 1, 'unit_price_kobo' => 200_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $this->postJson("/api/invoices/{$withinGraceId}/apply-late-fee")->assertStatus(422);

        // Invoice 2: Past due by 10 days, grace 3 days, 10% on ₦1,000,000 = ₦100,000, capped at ₦40,000
        $cappedId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->subDays(25)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(),
            'mark_sent' => true,
            'late_fee_enabled' => true,
            'late_fee_type' => 'percent',
            'late_fee_value' => 10.0,
            'late_fee_grace_days' => 3,
            'late_fee_max_kobo' => 40_000_00,
            'items' => [
                ['description' => 'Turbine Maintenance', 'quantity' => 1, 'unit_price_kobo' => 1_000_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $applyRes = $this->postJson("/api/invoices/{$cappedId}/apply-late-fee", [
            'reason' => '10 days overdue past 3-day grace window',
        ])->assertOk();

        $applyRes->assertJsonPath('invoice.late_fee_kobo', 40_000_00)
            ->assertJsonPath('invoice.effective_payable_kobo', 1_040_000_00)
            ->assertJsonPath('invoice.balance_kobo', 1_040_000_00)
            ->assertJsonPath('invoice.status', Invoice::STATUS_OVERDUE);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.late_fee_applied')
                ->where('subject_id', Invoice::where('uuid', $cappedId)->value('id'))
                ->exists()
        );

        // Duplicate late fee application is blocked (422)
        $this->postJson("/api/invoices/{$cappedId}/apply-late-fee")->assertStatus(422);

        // Invoice 3: Past due by 5 days, grace 2 days, fixed late fee ₦15,000 -> applied via artisan command
        $autoId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'mark_sent' => true,
            'late_fee_enabled' => true,
            'late_fee_type' => 'fixed',
            'late_fee_fixed_kobo' => 15_000_00,
            'late_fee_grace_days' => 2,
            'items' => [
                ['description' => 'Valve Replacement', 'quantity' => 1, 'unit_price_kobo' => 200_000_00],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $this->artisan('collectng:apply-late-fees')->assertExitCode(0);

        $this->assertSame(0, Invoice::where('uuid', $withinGraceId)->firstOrFail()->late_fee_kobo);

        $autoInv = Invoice::where('uuid', $autoId)->firstOrFail();
        $this->assertSame(15_000_00, $autoInv->late_fee_kobo);
        $this->assertSame(215_000_00, $autoInv->balance_kobo);
        $this->assertSame(Invoice::STATUS_OVERDUE, $autoInv->status);

        // Running the command again is idempotent (no duplicate fee)
        $this->artisan('collectng:apply-late-fees')->assertExitCode(0);
        $this->assertSame(15_000_00, $autoInv->fresh()->late_fee_kobo);
    }

    public function test_public_invoice_endpoint_and_pdf_export_render_updated_terms(): void
    {
        [$owner, , $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $draftRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'mark_sent' => false,
            'items' => [
                ['description' => 'Solar Inverter Kit', 'quantity' => 1, 'unit_price_kobo' => 400_000_00],
            ],
        ])->assertStatus(201);

        $invoiceId = $draftRes->json('invoice.id');
        $publicToken = $draftRes->json('invoice.public_token');

        $this->patchJson("/api/invoices/{$invoiceId}/payment-terms", [
            'early_discount_enabled' => true,
            'early_discount_rate' => 4.0,
            'early_discount_days' => 7,
            'late_fee_enabled' => true,
            'late_fee_type' => 'percent',
            'late_fee_value' => 8.0,
            'late_fee_grace_days' => 5,
            'late_fee_max_kobo' => 30_000_00,
        ])->assertOk();

        $this->postJson("/api/invoices/{$invoiceId}/send")->assertOk();

        $pubRes = $this->getJson("/api/public/invoices/{$publicToken}")->assertOk();
        $pubRes->assertJsonPath('invoice.early_discount_enabled', true)
            ->assertJsonPath('invoice.early_discount_rate', 4)
            ->assertJsonPath('invoice.early_discount_days', 7)
            ->assertJsonPath('invoice.early_discount_deadline', '2026-12-01')
            ->assertJsonPath('invoice.early_discount_potential_kobo', 16_000_00)
            ->assertJsonPath('invoice.late_fee_enabled', true)
            ->assertJsonPath('invoice.late_fee_type', 'percent')
            ->assertJsonPath('invoice.late_fee_value', 8)
            ->assertJsonPath('invoice.late_fee_grace_days', 5)
            ->assertJsonPath('invoice.late_fee_max_kobo', 30_000_00)
            ->assertJsonPath('invoice.effective_payable_kobo', 400_000_00)
            ->assertJsonPath('invoice.balance_kobo', 400_000_00);

        $pdfRes = $this->get("/api/invoices/{$invoiceId}/pdf");
        $pdfRes->assertOk();
        $this->assertSame('application/pdf', $pdfRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());
    }
}
