<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DebtorLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_debtor_ledger_aggregates_aging_buckets_and_sorts_by_overdue_exposure(): void
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Lagos Supply Co.',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner']);

        $currentDebtor = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ada Obi',
            'company_name' => 'Zeta Retail',
            'phone' => '08031110001',
            'credit_limit_kobo' => 5_000_000,
            'payment_terms_days' => 14,
        ]);

        $overdueDebtor = Customer::create([
            'business_id' => $business->id,
            'name' => 'Chinedu Okafor',
            'company_name' => 'Alpha Haulage',
            'phone' => '08031110002',
            'credit_limit_kobo' => 2_000_000,
            'payment_terms_days' => 30,
        ]);

        $settledCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Paid Client',
            'phone' => '08031110003',
        ]);

        // Current invoice (not yet due) for Zeta Retail: ₦30,000 balance
        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $currentDebtor->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-001',
            'public_token' => 'tok-curr-1',
            'issue_date' => now()->subDays(2)->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'subtotal_kobo' => 3_000_000,
            'total_kobo' => 3_000_000,
            'net_payable_kobo' => 3_000_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        // Overdue 45 days partial invoice for Alpha Haulage: ₦25,000 billed, ₦5,000 paid -> ₦20,000 overdue
        $oldInvoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $overdueDebtor->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-002',
            'public_token' => 'tok-over-1',
            'issue_date' => now()->subDays(60)->toDateString(),
            'due_date' => now()->subDays(45)->toDateString(),
            'subtotal_kobo' => 2_500_000,
            'total_kobo' => 2_500_000,
            'net_payable_kobo' => 2_500_000,
            'paid_kobo' => 500_000,
            'status' => Invoice::STATUS_PARTIAL,
        ]);

        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $oldInvoice->id,
            'customer_id' => $overdueDebtor->id,
            'amount_kobo' => 500_000,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_CONFIRMED,
            'reference' => 'TRF-9001',
            'paid_at' => now()->subDays(10),
        ]);

        // Paid customer should not appear in open debtor rows
        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $settledCustomer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-003',
            'public_token' => 'tok-paid-1',
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'subtotal_kobo' => 1_000_000,
            'total_kobo' => 1_000_000,
            'net_payable_kobo' => 1_000_000,
            'paid_kobo' => 1_000_000,
            'status' => Invoice::STATUS_PAID,
        ]);

        Sanctum::actingAs($owner);

        $res = $this->getJson('/api/debtors');
        $res->assertOk()
            ->assertJsonPath('summary.total_receivables_kobo', 5_000_000)
            ->assertJsonPath('summary.overdue_receivables_kobo', 2_000_000)
            ->assertJsonPath('summary.current_receivables_kobo', 3_000_000)
            ->assertJsonPath('summary.debtors_count', 2)
            ->assertJsonPath('summary.overdue_debtors_count', 1)
            ->assertJsonPath('summary.aging.current_kobo', 3_000_000)
            ->assertJsonPath('summary.aging.days_31_60_kobo', 2_000_000);

        // Default sort is overdue_desc, so Alpha Haulage appears before Zeta Retail even though Zeta owes more total
        $debtors = $res->json('debtors');
        $this->assertCount(2, $debtors);
        $this->assertSame($overdueDebtor->id, $debtors[0]['customer_id']);
        $this->assertSame(2_000_000, $debtors[0]['days_31_60_kobo']);
        $this->assertSame(45, $debtors[0]['max_days_overdue']);
        $this->assertSame(100, $debtors[0]['credit_utilization_percent']);
        $this->assertSame($currentDebtor->id, $debtors[1]['customer_id']);

        // Bucket filter
        $this->getJson('/api/debtors?bucket=days_31_60')
            ->assertOk()
            ->assertJsonCount(1, 'debtors')
            ->assertJsonPath('debtors.0.customer_id', $overdueDebtor->id);

        // Sort by balance_desc puts Zeta Retail (₦30k) first
        $this->getJson('/api/debtors?sort=balance_desc')
            ->assertOk()
            ->assertJsonPath('debtors.0.customer_id', $currentDebtor->id);

        // Running statement check
        $stmt = $this->getJson("/api/debtors/{$overdueDebtor->uuid}/statement");
        $stmt->assertOk()
            ->assertJsonPath('summary.total_billed_kobo', 2_500_000)
            ->assertJsonPath('summary.total_paid_kobo', 500_000)
            ->assertJsonPath('summary.outstanding_kobo', 2_000_000)
            ->assertJsonPath('summary.overdue_kobo', 2_000_000)
            ->assertJsonCount(1, 'open_invoices')
            ->assertJsonCount(2, 'ledger_entries')
            ->assertJsonPath('ledger_entries.0.type', 'invoice')
            ->assertJsonPath('ledger_entries.0.running_balance_kobo', 2_500_000)
            ->assertJsonPath('ledger_entries.1.type', 'payment')
            ->assertJsonPath('ledger_entries.1.running_balance_kobo', 2_000_000);
    }

    public function test_debtor_ledger_respects_rbac_and_exports_csv_safely(): void
    {
        $owner = User::factory()->create();
        $sales = User::factory()->create();
        $accountant = User::factory()->create();
        $otherUser = User::factory()->create();

        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Abuja Metals Ltd',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner']);
        $business->users()->attach($sales->id, ['role' => 'sales']);
        $business->users()->attach($accountant->id, ['role' => 'accountant']);

        $otherBusiness = Business::create([
            'owner_id' => $otherUser->id,
            'name' => 'Other Co.',
        ]);
        $otherBusiness->users()->attach($otherUser->id, ['role' => 'owner']);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => '=EVIL()',
            'company_name' => 'Dangerous Sheet Co',
            'phone' => '08035556666',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-099',
            'public_token' => 'tok-csv-1',
            'issue_date' => now()->subDays(15)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'subtotal_kobo' => 1_500_000,
            'total_kobo' => 1_500_000,
            'net_payable_kobo' => 1_500_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_OVERDUE,
        ]);

        // Sales cannot view company-wide debtor ledger
        Sanctum::actingAs($sales);
        $this->getJson('/api/debtors')->assertForbidden();

        // Cross-tenant isolation on statement
        Sanctum::actingAs($otherUser);
        $this->getJson("/api/debtors/{$customer->uuid}/statement")->assertNotFound();

        // Accountant can view debtor ledger and export CSV
        Sanctum::actingAs($accountant);
        $this->getJson('/api/debtors')->assertOk()->assertJsonCount(1, 'debtors');

        $csvRes = $this->get('/api/debtors/export.csv');
        $csvRes->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString("'=EVIL()", $csv);
        $this->assertStringContainsString('15000.00', $csv);
        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $business->id,
            'action' => 'export.debtors_csv',
        ]);
    }
}
