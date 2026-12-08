<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Customers\Services\CreditLimitService;
use Modules\Invoicing\Services\EInvoiceService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Shared\Services\Money;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Customers\Services\CustomerService;
use Modules\Customers\Services\DebtorLedgerService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class M5FintechComplianceTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(array $bizOverrides = []): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Aba Precision Fintech Ltd',
            'rc_number' => 'RC-998877',
            'tin' => '44001122-0001',
            'tax_office' => 'NRS MSTO Ikeja',
            'address' => '12 Allen Avenue, Ikeja, Lagos',
            'email' => 'finance@abaprecision.ng',
            'default_vat_rate' => 7.5,
            'vat_registered' => true,
            'default_wht_rate' => 0.0,
            'wht_agent' => true,
            'einvoice_mode' => 'readiness',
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
            'name' => 'Ngozi Nwosu',
            'company_name' => 'Eastern Trade Hub Ltd',
            'email' => 'ap@easterntrade.ng',
            'phone' => '+2348091234567',
            'tin' => '55112233-0001',
            'credit_limit_kobo' => 50_000_000_00,
            'payment_terms_days' => 14,
        ]);

        return [$owner, $business, $customer];
    }

    public function test_pure_integer_kobo_math_eliminates_float_drift_and_handles_large_values(): void
    {
        // Classic IEEE-754 float drift boundaries
        $this->assertSame(12, Money::percentOf(1000, 1.15));
        $this->assertSame(46, Money::percentOf(1000, 4.55));
        $this->assertSame(25, Money::percentOf(333, 7.5));
        $this->assertSame(1, Money::percentOf(10, 7.5));
        $this->assertSame(2, Money::percentOf(20, '7.5'));
        $this->assertSame(50, Money::percentOf(1000, 5));
        $this->assertSame(0, Money::percentOf(1000, 0));
        $this->assertSame(0, Money::percentOf(0, 7.5));
        $this->assertSame(0, Money::percentOf(-500, 7.5));
        $this->assertSame(15, Money::percentOf(1000, '1.5e0'));

        // Large amounts exceeding 2^53 float exactness (limb fallback path)
        $huge = 9_007_199_254_740_993; // 2^53 + 1
        $this->assertSame(675_539_944_105_574, Money::percentOf($huge, 7.5));
        $this->assertSame(1_000_000_000_000_000, Money::multiplyDecimalHalfUp(1_000_000_000, 1_000_000));
        $this->assertSame(1150, Money::multiplyDecimalHalfUp(1000, 1.15));
        $this->assertSame(125, Money::multiplyDecimalHalfUp(1000, '0.125'));

        // Pro-rata integer helper & bounds
        $this->assertSame(0, Money::proRata(10_000, 0, 100));
        $this->assertSame(0, Money::proRata(10_000, 50, 0));
        $this->assertSame(0, Money::proRata(-100, 50, 100));
        $this->assertSame(10_000, Money::proRata(10_000, 150, 100));
        $this->assertSame(1, Money::proRata(1, 1, 2));
        $this->assertSame(4_503_599_627_370_497, Money::proRata($huge, 1, 2));

        // Integer formatting without float division
        $this->assertSame('0.00', Money::formatDecimal(0));
        $this->assertSame('1.05', Money::formatDecimal(105));
        $this->assertSame('-1.05', Money::formatDecimal(-105));
        $this->assertSame('90071992547409.93', Money::formatDecimal($huge));

        $this->assertSame('₦0.00', Money::formatNaira(0));
        $this->assertSame('₦1.05', Money::formatNaira(105));
        $this->assertSame('-₦1.05', Money::formatNaira(-105));
        $this->assertSame('₦90,071,992,547,409.93', Money::formatNaira($huge));
    }

    public function test_invoice_bucket_discount_vat_allocation_and_payment_guards(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Odd prime subtotals with fractional qty and non-divisible discount across 3 buckets
        $res = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'vat_rate' => 7.5,
            'wht_rate' => 0,
            'early_discount_enabled' => true,
            'early_discount_rate' => 1.15,
            'early_discount_days' => 7,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Taxable A', 'quantity' => 1, 'unit_price_kobo' => 100_003, 'tax_treatment' => 'taxable'],
                ['description' => 'Taxable B', 'quantity' => 1, 'unit_price_kobo' => 100_003, 'tax_treatment' => 'taxable'],
                ['description' => 'Zero Rated C', 'quantity' => 1, 'unit_price_kobo' => 100_003, 'tax_treatment' => 'zero_rated'],
                ['description' => 'Exempt D', 'quantity' => 1, 'unit_price_kobo' => 100_003, 'tax_treatment' => 'exempt'],
            ],
        ])->assertStatus(201);

        $inv = Invoice::where('uuid', $res->json('invoice.id'))->with('items')->firstOrFail();

        $this->assertSame(400_012, $inv->subtotal_kobo);
        $this->assertSame(40_001, $inv->discount_kobo);
        $this->assertSame(
            $inv->subtotal_kobo - $inv->discount_kobo,
            $inv->taxable_subtotal_kobo + $inv->zero_rated_subtotal_kobo + $inv->exempt_subtotal_kobo
        );
        $this->assertSame(Money::percentOf($inv->taxable_subtotal_kobo, 7.5), $inv->vat_kobo);
        $this->assertSame($inv->vat_kobo, (int) $inv->items->sum('vat_kobo'));
        $this->assertSame(
            Money::percentOf($inv->net_payable_kobo, 1.15),
            $inv->early_discount_potential_kobo
        );

        // Overpayment guard on recordPayment (422 via API)
        $this->postJson("/api/invoices/{$inv->uuid}/payments", [
            'amount_kobo' => $inv->net_payable_kobo + 1,
            'method' => 'bank_transfer',
        ])->assertStatus(422);

        // Zero amount rejected
        $this->postJson("/api/invoices/{$inv->uuid}/payments", [
            'amount_kobo' => 0,
            'method' => 'bank_transfer',
        ])->assertStatus(422);

        // Two pending transfer proofs cannot both be approved if second causes overpayment
        $invoiceService = app(InvoiceService::class);
        $p1 = $invoiceService->recordPayment($inv, [
            'amount_kobo' => $inv->net_payable_kobo,
            'method' => 'bank_transfer',
            'reference' => 'PEND-1',
        ], Payment::STATUS_PENDING);
        $p2 = $invoiceService->recordPayment($inv, [
            'amount_kobo' => 100,
            'method' => 'bank_transfer',
            'reference' => 'PEND-2',
        ], Payment::STATUS_PENDING);

        $invoiceService->verifyPayment($p1, true, $owner);
        $this->assertSame(Invoice::STATUS_PAID, $inv->fresh()->status);

        $this->expectException(InvalidArgumentException::class);
        try {
            $invoiceService->verifyPayment($p2, true, $owner);
        } finally {
            // Rejecting duplicate pending proof remains allowed
            $rejected = $invoiceService->verifyPayment($p2, false, $owner);
            $this->assertSame(Payment::STATUS_REJECTED, $rejected->status);
        }
    }

    public function test_effective_payable_alignment_and_escape_like_across_credit_debtor_and_customer_services(): void
    {
        [$owner, $business, $earlyCustomer] = $this->setupWorkspace([
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
        ]);
        Sanctum::actingAs($owner);

        $lateCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => '100% Wildcard_User',
            'company_name' => 'Alpha_Corp',
            'phone' => '+2348039998888',
            'credit_limit_kobo' => 1_000_000_00,
            'payment_terms_days' => 14,
        ]);

        // Customer 1: settles in full via 5% early discount (paid 950k on 1M net)
        $earlyInvRes = $this->postJson('/api/invoices', [
            'customer_id' => $earlyCustomer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'mark_sent' => true,
            'early_discount_enabled' => true,
            'early_discount_rate' => 5.0,
            'early_discount_days' => 10,
            'items' => [['description' => 'Early Item', 'quantity' => 1, 'unit_price_kobo' => 1_000_000_00]],
        ])->assertStatus(201);
        $earlyUuid = $earlyInvRes->json('invoice.id');

        $this->postJson("/api/invoices/{$earlyUuid}/payments", [
            'amount_kobo' => 950_000_00,
            'method' => 'bank_transfer',
            'paid_at' => '2026-11-24 10:00:00',
        ])->assertStatus(201);

        // Customer 2: overdue with ₦25,000 late fee applied and partial payment of ₦100,000 on ₦200,000 net -> ₦125,000 remaining
        $lateInvRes = $this->postJson('/api/invoices', [
            'customer_id' => $lateCustomer->id,
            'issue_date' => now()->subDays(25)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(),
            'mark_sent' => true,
            'late_fee_enabled' => true,
            'late_fee_type' => 'fixed',
            'late_fee_fixed_kobo' => 25_000_00,
            'late_fee_grace_days' => 2,
            'items' => [['description' => 'Late Item', 'quantity' => 1, 'unit_price_kobo' => 200_000_00]],
        ])->assertStatus(201);
        $lateUuid = $lateInvRes->json('invoice.id');

        $this->postJson("/api/invoices/{$lateUuid}/apply-late-fee")->assertOk();
        $this->postJson("/api/invoices/{$lateUuid}/payments", [
            'amount_kobo' => 100_000_00,
            'method' => 'bank_transfer',
        ])->assertStatus(201);

        // CreditLimitService alignment
        $creditLimits = app(CreditLimitService::class);
        $this->assertSame(0, $creditLimits->outstandingExposureKobo($earlyCustomer));
        $this->assertSame(125_000_00, $creditLimits->outstandingExposureKobo($lateCustomer));

        // CustomerService views + totals alignment
        $customerService = app(CustomerService::class);
        $unpaid = $customerService->paginateForBusiness($business, '', 20, 'unpaid');
        $this->assertSame([$lateCustomer->id], collect($unpaid->items())->pluck('id')->all());
        $this->assertSame(125_000_00, $unpaid->items()[0]->outstanding_kobo);
        $this->assertSame(225_000_00, $unpaid->items()[0]->total_billed_kobo);

        $settled = $customerService->paginateForBusiness($business, '', 20, 'settled');
        $this->assertSame([$earlyCustomer->id], collect($settled->items())->pluck('id')->all());
        $this->assertSame(0, $settled->items()[0]->outstanding_kobo);
        $this->assertSame(950_000_00, $settled->items()[0]->total_billed_kobo);

        // escapeLike safety: literal '%' and '_' should match ONLY $lateCustomer, not $earlyCustomer
        $searchPercent = $customerService->paginateForBusiness($business, '100%', 20);
        $this->assertCount(1, $searchPercent->items());
        $this->assertSame($lateCustomer->id, $searchPercent->items()[0]->id);

        $searchUnderscore = $customerService->paginateForBusiness($business, 'Alpha_Corp', 20);
        $this->assertCount(1, $searchUnderscore->items());
        $this->assertSame($lateCustomer->id, $searchUnderscore->items()[0]->id);

        $profile = $customerService->loadProfileWithExposure($business, $lateCustomer);
        $this->assertSame(125_000_00, $profile->outstanding_kobo);
        $this->assertSame(125_000_00, $profile->overdue_kobo);
        $this->assertSame(225_000_00, $profile->total_billed_kobo);

        // DebtorLedgerService alignment & escapeLike
        $debtors = app(DebtorLedgerService::class);
        $ledgerPage = $debtors->paginateDebtors($business, '100%', 'all', 'overdue_desc', 15, 1);
        $this->assertSame(125_000_00, $ledgerPage['summary']['total_receivables_kobo']);
        $this->assertCount(1, $ledgerPage['paginator']->items());
        $this->assertSame(125_000_00, $ledgerPage['paginator']->items()[0]['outstanding_kobo']);

        $stmt = $debtors->customerStatement($business, $lateCustomer);
        $this->assertSame(225_000_00, $stmt['summary']['total_billed_kobo']);
        $this->assertSame(125_000_00, $stmt['summary']['outstanding_kobo']);
        $this->assertSame(125_000_00, $stmt['open_invoices'][0]['balance_kobo']);
    }

    public function test_tax_report_pro_rata_vat_request_validation_and_csv_hardening(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // TaxSummaryRequest validates report_type and date ordering
        $this->getJson('/api/reports/tax-summary/csv?report_type=invalid_type')->assertStatus(422);
        $this->getJson('/api/reports/tax-summary?from_date=2026-12-01&to_date=2026-11-01')->assertStatus(422);

        // Empty period returns zeroed totals and header-only CSVs across all 3 report types
        $emptySummary = $this->getJson('/api/reports/tax-summary?from_date=2025-01-01&to_date=2025-01-31')
            ->assertOk();
        $emptySummary->assertJsonPath('totals.invoices_count', 0)
            ->assertJsonPath('totals.vat_collected_pro_rata_kobo', 0)
            ->assertJsonPath('totals.outstanding_kobo', 0);

        foreach (['accountant_vat_wht', 'monthly_vat', 'wht_schedule'] as $type) {
            $emptyCsv = $this->get("/api/reports/tax-summary/csv?report_type={$type}&from_date=2025-01-01&to_date=2025-01-31")
                ->assertOk();
            $this->assertStringContainsString('text/csv; charset=UTF-8', (string) $emptyCsv->headers->get('Content-Type'));
            $this->assertSame('nosniff', $emptyCsv->headers->get('X-Content-Type-Options'));
            $lines = array_values(array_filter(explode("\n", trim($emptyCsv->streamedContent()))));
            $this->assertCount(1, $lines);
        }

        // Poisoned customer & invoice metadata for CSV injection check
        $evilCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => '=CMD|calc',
            'company_name' => '+EVIL_CORP',
            'phone' => '+2348011112222',
            'tin' => '@123456',
        ]);

        // Invoice 1: Early discount settled in full -> 100% pro-rata VAT collected, 0 outstanding
        // Subtotal ₦100,000, VAT 7.5% = ₦7,500, WHT 0 -> Net ₦107,500; 2% early discount = ₦2,150 -> Effective ₦105,350
        $inv1Uuid = $this->postJson('/api/invoices', [
            'customer_id' => $evilCustomer->id,
            'issue_date' => '2026-11-10',
            'due_date' => '2026-12-10',
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'wht_category' => '-Advisory',
            'early_discount_enabled' => true,
            'early_discount_rate' => 2.0,
            'early_discount_days' => 10,
            'mark_sent' => true,
            'items' => [['description' => 'Taxable Service', 'quantity' => 1, 'unit_price_kobo' => 100_000_00, 'tax_treatment' => 'taxable']],
        ])->assertStatus(201)->json('invoice.id');

        $inv1 = Invoice::where('uuid', $inv1Uuid)->firstOrFail();
        // Net = 10,000,000 + 750,000 - 500,000 = 10,250,000; 2% early discount = 205,000; effective = 10,045,000
        $this->postJson("/api/invoices/{$inv1Uuid}/payments", [
            'amount_kobo' => 10_045_000,
            'method' => 'bank_transfer',
            'paid_at' => '2026-11-12 09:00:00',
        ])->assertStatus(201);

        $this->postJson("/api/invoices/{$inv1Uuid}/wht-credit-note", [
            'wht_credit_note_number' => 'WHT-99',
        ])->assertOk();
        $inv1->refresh()->update([
            'wht_credit_note_number' => "\tWHT-99",
            'einvoice_irn' => "\nIRN-99",
        ]);

        // Invoice 2: 100% early discount edge case (effective_payable_kobo = 0) & zero-rated/exempt items
        $inv2 = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-ZERO',
            'public_token' => 'tok-zero-1',
            'issue_date' => '2026-11-15',
            'due_date' => '2026-12-15',
            'subtotal_kobo' => 100_000,
            'taxable_subtotal_kobo' => 0,
            'non_taxable_subtotal_kobo' => 100_000,
            'zero_rated_subtotal_kobo' => 60_000,
            'exempt_subtotal_kobo' => 40_000,
            'vat_rate' => 7.5,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'early_discount_kobo' => 100_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        // Invoice 3: Partial payment with late fee applied
        // Net = 100,000 + 7,500 = 107,500; Late fee = 12,500 -> Effective = 120,000; Paid = 60,000 -> 50% pro-rata VAT = 3,750, Balance = 60,000
        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-LATE-PART',
            'public_token' => 'tok-late-part-1',
            'issue_date' => '2026-11-16',
            'due_date' => '2026-11-20',
            'subtotal_kobo' => 100_000,
            'taxable_subtotal_kobo' => 100_000,
            'non_taxable_subtotal_kobo' => 0,
            'vat_rate' => 7.5,
            'vat_kobo' => 7_500,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 107_500,
            'net_payable_kobo' => 107_500,
            'late_fee_kobo' => 12_500,
            'paid_kobo' => 60_000,
            'status' => Invoice::STATUS_PARTIAL,
        ]);

        // Excluded documents: quotation, proforma, draft, void, credit_pending
        $this->postJson('/api/quotes', [
            'customer_id' => $customer->id,
            'document_type' => 'quotation',
            'issue_date' => '2026-11-15',
            'due_date' => '2026-12-15',
            'items' => [['description' => 'Quote Ignored', 'quantity' => 1, 'unit_price_kobo' => 900_000_00]],
        ])->assertStatus(201);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-VOID',
            'public_token' => 'tok-void-1',
            'issue_date' => '2026-11-15',
            'due_date' => '2026-12-15',
            'subtotal_kobo' => 500_000,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'status' => Invoice::STATUS_VOID,
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-HELD',
            'public_token' => 'tok-held-1',
            'issue_date' => '2026-11-15',
            'due_date' => '2026-12-15',
            'subtotal_kobo' => 500_000,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'status' => Invoice::STATUS_DRAFT,
            'credit_approval_status' => Invoice::CREDIT_PENDING,
        ]);

        $summary = $this->getJson('/api/reports/tax-summary?from_date=2026-11-01&to_date=2026-11-30')
            ->assertOk();

        $summary->assertJsonPath('totals.invoices_count', 3)
            ->assertJsonPath('totals.vat_billed_kobo', 757_500)
            ->assertJsonPath('totals.vat_collected_pro_rata_kobo', 753_750)
            ->assertJsonPath('totals.early_discounts_kobo', 305_000)
            ->assertJsonPath('totals.late_fees_kobo', 12_500)
            ->assertJsonPath('totals.outstanding_kobo', 60_000)
            ->assertJsonPath('totals.zero_rated_sales_kobo', 60_000)
            ->assertJsonPath('totals.exempt_sales_kobo', 40_000);

        $csvAcct = $this->get('/api/reports/tax-summary/csv?report_type=accountant_vat_wht&from_date=2026-11-01&to_date=2026-11-30')
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString("'+EVIL_CORP", $csvAcct);
        $this->assertStringContainsString("'@123456", $csvAcct);
        $this->assertStringContainsString("'-Advisory", $csvAcct);
        $this->assertStringContainsString("'\tWHT-99", $csvAcct);
        $this->assertStringContainsString("'\nIRN-99", $csvAcct);
        $this->assertStringContainsString('100450.00', $csvAcct);
        $this->assertStringNotContainsString('INV-2026-VOID', $csvAcct);
        $this->assertStringNotContainsString('INV-2026-HELD', $csvAcct);

        $csvWht = $this->get('/api/reports/tax-summary/csv?report_type=wht_schedule&from_date=2026-11-01&to_date=2026-11-30')
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString("'+EVIL_CORP", $csvWht);
        $this->assertStringContainsString('5000.00', $csvWht);

        $csvMonthly = $this->get('/api/reports/tax-summary/csv?report_type=monthly_vat&from_date=2026-11-01&to_date=2026-11-30')
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('2026-11', $csvMonthly);
        $this->assertStringContainsString('7537.50', $csvMonthly);
    }

    public function test_einvoice_compliance_and_pdf_document_template_qr_logo_hardening(): void
    {
        Storage::fake('public');
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Draft formal invoice & proforma & quotation
        $draftInv = app(InvoiceService::class)->create($business, $customer, [
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'mark_sent' => false,
            'items' => [
                ['description' => 'Server Rack', 'quantity' => 1, 'unit_price_kobo' => 100_000_00, 'hsn_sac_code' => '   '],
            ],
        ], $owner);

        $einvoices = app(EInvoiceService::class);
        $readiness = $einvoices->checkReadiness($draftInv);
        $hsnCheck = collect($readiness['checks'])->firstWhere('key', 'hsn_sac_codes');
        $this->assertFalse($hsnCheck['passed']);

        // buildPayload rejects untrusted phishing host and includes payment adjustment fields + qr_metadata
        $draftInv->update([
            'early_discount_kobo' => 100_000,
            'late_fee_kobo' => 25_000,
        ]);
        $payload = $einvoices->buildPayload($draftInv->fresh(), 'https://phishing.evil.example');
        $this->assertStringStartsWith(
            rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/').'/i/',
            $payload['verification_url']
        );
        $this->assertSame(100_000, $payload['tax_total']['early_discount_kobo']);
        $this->assertSame(25_000, $payload['tax_total']['late_fee_kobo']);
        $this->assertSame($draftInv->fresh()->effective_payable_kobo, $payload['tax_total']['effective_payable_kobo']);
        $this->assertSame(7.5, $payload['invoice_lines'][0]['vat_rate_percent']);
        $this->assertArrayHasKey('qr_metadata', $payload);

        // Quotes/proformas/voids/credit-pending rejected by preparePayload & submitToConfiguredEndpoint
        $quote = app(InvoiceService::class)->create($business, $customer, [
            'document_type' => Invoice::DOC_QUOTATION,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'items' => [['description' => 'Proposal', 'quantity' => 1, 'unit_price_kobo' => 100_000]],
        ], $owner);

        try {
            $einvoices->preparePayload($quote, $owner);
            $this->fail('Expected RuntimeException for quotation in preparePayload.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('formal tax invoices', $e->getMessage());
        }

        // APP live clearance updates einvoice_payload with IRN, CSID, official_clearance, qr_metadata
        Http::fake([
            'https://mbs-live.example.ng/*' => Http::response([
                'irn' => 'NRS-IRN-2026-001',
                'csid' => 'NRS-CSID-XYZ',
            ], 200),
        ]);
        $business->update([
            'einvoice_mode' => 'sandbox',
            'einvoice_provider' => 'nrs_mbs_app',
            'einvoice_endpoint_url' => 'https://mbs-live.example.ng/submit',
            'einvoice_client_id' => 'cid',
            'einvoice_api_secret' => 'sec-1234',
        ]);

        $cleared = $einvoices->submitToConfiguredEndpoint($draftInv->fresh(), $owner);
        $this->assertSame(Invoice::EINVOICE_CLEARED, $cleared->einvoice_status);
        $this->assertSame('NRS-IRN-2026-001', $cleared->einvoice_payload['irn']);
        $this->assertSame('NRS-CSID-XYZ', $cleared->einvoice_payload['csid']);
        $this->assertTrue($cleared->einvoice_payload['official_clearance']);
        $this->assertSame('NRS-IRN-2026-001', $cleared->einvoice_payload['qr_metadata']['irn']);

        // PdfDocumentService: non-raster logo safely skipped, empty public_token skips QR, draft invoice uses invoice template, proforma uses proforma template
        Storage::disk('public')->put('logos/evil.svg', '<svg><script>alert(1)</script></svg>');
        $business->update(['logo_path' => 'logos/evil.svg']);
        $draftInv->update(['public_token' => '']);

        $pdfs = app(PdfDocumentService::class);
        $draftPdfBytes = $pdfs->generateInvoicePdf($draftInv->fresh());
        $this->assertStringStartsWith('%PDF-', $draftPdfBytes);

        $proforma = app(InvoiceService::class)->create($business, $customer, [
            'document_type' => Invoice::DOC_PROFORMA,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'items' => [['description' => 'Advance Item', 'quantity' => 1, 'unit_price_kobo' => 50_000]],
        ], $owner);
        $proformaPdfBytes = $pdfs->generateInvoicePdf($proforma);
        $this->assertStringStartsWith('%PDF-', $proformaPdfBytes);
        $this->assertTrue(
            $business->documentTemplates()->where('type', DocumentTemplate::TYPE_PROFORMA)->exists()
        );
    }
}
