<?php

namespace Tests\Feature;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NigerianTaxAndEInvoicingTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(array $bizOverrides = []): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Aso Rock Agro & Tech Ltd',
            'rc_number' => 'RC-1458902',
            'tin' => '23019485-0001',
            'tax_office' => 'NRS MSTO Victoria Island',
            'address' => '18 Adeola Odeku, Victoria Island, Lagos',
            'email' => 'tax@asorocktech.ng',
            'default_vat_rate' => 7.5,
            'vat_registered' => true,
            'default_wht_rate' => 5.0,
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
            'name' => 'Yusuf Danjuma',
            'company_name' => 'Northern Logistics Plc',
            'email' => 'private.ap@northernlogistics.ng',
            'phone' => '+2348091112233',
            'tin' => '10884422-0001',
            'address' => '24 Ahmadu Bello Way, Kaduna',
            'credit_limit_kobo' => 50_000_000_00,
        ]);

        return [$owner, $business, $customer];
    }

    public function test_taxable_zero_rated_and_exempt_invoice_math_and_vat_registration_config(): void
    {
        [$owner, , $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Line 1: ₦200,000 standard VAT
        // Line 2: ₦100,000 zero-rated
        // Line 3: ₦100,000 exempt
        // Subtotal = ₦400,000, Discount 10% = ₦40,000
        // Discounted Taxable = ₦180,000, Zero-Rated = ₦90,000, Exempt = ₦90,000 (Non-taxable = ₦180,000)
        // VAT 7.5% ONLY on ₦180,000 taxable = ₦13,500
        // WHT 5.0% on ₦360,000 discounted invoice base = ₦18,000
        // Net payable = ₦360,000 + ₦13,500 - ₦18,000 = ₦355,500 (35,550,000 kobo)
        $res = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'wht_category' => 'Supplies & Goods (2% / 5%)',
            'mark_sent' => true,
            'items' => [
                [
                    'description' => 'Cloud Server Provisioning',
                    'quantity' => 1,
                    'unit_price_kobo' => 200_000_00,
                    'tax_treatment' => 'taxable',
                    'hsn_sac_code' => '998315',
                ],
                [
                    'description' => 'Basic Agro Seeds (Zero-Rated)',
                    'quantity' => 1,
                    'unit_price_kobo' => 100_000_00,
                    'tax_treatment' => 'zero_rated',
                    'hsn_sac_code' => '120991',
                ],
                [
                    'description' => 'Essential Medical Supplies (Exempt)',
                    'quantity' => 1,
                    'unit_price_kobo' => 100_000_00,
                    'tax_treatment' => 'exempt',
                    'hsn_sac_code' => '300490',
                ],
            ],
        ])->assertStatus(201);

        $res->assertJsonPath('invoice.subtotal_kobo', 40_000_000)
            ->assertJsonPath('invoice.discount_kobo', 4_000_000)
            ->assertJsonPath('invoice.taxable_subtotal_kobo', 18_000_000)
            ->assertJsonPath('invoice.non_taxable_subtotal_kobo', 18_000_000)
            ->assertJsonPath('invoice.zero_rated_subtotal_kobo', 9_000_000)
            ->assertJsonPath('invoice.exempt_subtotal_kobo', 9_000_000)
            ->assertJsonPath('invoice.vat_kobo', 1_350_000)
            ->assertJsonPath('invoice.wht_kobo', 1_800_000)
            ->assertJsonPath('invoice.net_payable_kobo', 35_550_000);

        // Non-VAT registered small business (<₦100M threshold) defaults to 0% VAT
        [$smallOwner, , $smallCustomer] = $this->setupWorkspace([
            'name' => 'Micro Crafts Studio',
            'vat_registered' => false,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
        ]);
        Sanctum::actingAs($smallOwner);
        $smallRes = $this->postJson('/api/invoices', [
            'customer_id' => $smallCustomer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Packaging Boxes', 'quantity' => 1, 'unit_price_kobo' => 100_000_00],
            ],
        ])->assertStatus(201);

        $smallRes->assertJsonPath('invoice.vat_rate', 0)
            ->assertJsonPath('invoice.vat_kobo', 0)
            ->assertJsonPath('invoice.net_payable_kobo', 100_000_00);
    }

    public function test_tax_reports_monthly_vat_wht_summary_and_csv_exports(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Month 1 (October 2026) invoice with WHT credit note logged
        $octInvId = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-10-15',
            'due_date' => '2026-10-29',
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'wht_category' => 'Consultancy (5%)',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Oct Advisory', 'quantity' => 1, 'unit_price_kobo' => 100_000_00, 'tax_treatment' => 'taxable'],
            ],
        ])->assertStatus(201)->json('invoice.id');

        $this->postJson("/api/invoices/{$octInvId}/wht-credit-note", [
            'wht_credit_note_number' => 'FIRS-WHT-2026-0091',
        ])->assertOk();

        // Month 2 (November 2026) invoice mixed taxable + exempt, WHT credit note pending
        $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-20',
            'due_date' => '2026-12-04',
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Nov Software', 'quantity' => 1, 'unit_price_kobo' => 200_000_00, 'tax_treatment' => 'taxable'],
                ['description' => 'Nov Educational Books', 'quantity' => 1, 'unit_price_kobo' => 100_000_00, 'tax_treatment' => 'exempt'],
            ],
        ])->assertStatus(201);

        $reportRes = $this->getJson('/api/reports/tax-summary?from_date=2026-10-01&to_date=2026-11-30')
            ->assertOk();

        $reportRes->assertJsonPath('totals.invoices_count', 2)
            ->assertJsonPath('totals.taxable_sales_kobo', 300_000_00)
            ->assertJsonPath('totals.non_taxable_sales_kobo', 100_000_00)
            ->assertJsonPath('totals.vat_billed_kobo', 22_500_00) // 7.5% of 300k
            ->assertJsonPath('totals.wht_deducted_kobo', 20_000_00) // 5% of 400k
            ->assertJsonPath('totals.wht_credit_notes_received_count', 1)
            ->assertJsonPath('totals.wht_pending_credit_note_kobo', 15_000_00)
            ->assertJsonPath('monthly_vat.0.month', '2026-11')
            ->assertJsonPath('monthly_vat.1.month', '2026-10')
            ->assertJsonPath('wht_by_customer.0.customer_tin', '10884422-0001');

        foreach (['accountant_vat_wht', 'monthly_vat', 'wht_schedule'] as $type) {
            $csvRes = $this->get("/api/reports/tax-summary/csv?report_type={$type}&from_date=2026-10-01&to_date=2026-11-30");
            $csvRes->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        }

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'report.tax_exported')
                ->exists()
        );
    }

    public function test_public_qr_verification_safety_and_nrs_mbs_einvoicing_readiness(): void
    {
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $invRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'lpo_number' => 'LPO-EXT-55',
            'internal_approval_ref' => 'SECRET-INTERNAL-APR-999',
            'credit_override' => true,
            'credit_override_reason' => 'Sensitive internal credit note',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Managed Fiber Link', 'quantity' => 1, 'unit_price_kobo' => 500_000_00, 'hsn_sac_code' => '998422'],
            ],
        ])->assertStatus(201);

        $invoiceId = $invRes->json('invoice.id');
        $publicToken = $invRes->json('invoice.public_token');

        // PDF renders with embedded QR code
        $pdfRes = $this->get("/api/invoices/{$invoiceId}/pdf");
        $pdfRes->assertOk();
        $this->assertSame('application/pdf', $pdfRes->headers->get('Content-Type'));

        // Public verification endpoint exposes safe authenticity fields and STRICTLY hides internal PII/governance fields
        $pubRes = $this->getJson("/api/public/invoices/{$publicToken}")->assertOk();
        $pubRes->assertJsonPath('authenticity.verified_record', true)
            ->assertJsonPath('authenticity.issuer_tin', '23019485-0001')
            ->assertJsonPath('authenticity.official_government_clearance', false)
            ->assertJsonPath('invoice.lpo_number', 'LPO-EXT-55')
            ->assertJsonMissing(['internal_approval_ref' => 'SECRET-INTERNAL-APR-999'])
            ->assertJsonMissing(['credit_override_reason' => 'Sensitive internal credit note'])
            ->assertJsonMissing(['email' => 'private.ap@northernlogistics.ng'])
            ->assertJsonMissing(['phone' => '+2348091112233']);

        // E-invoicing readiness builds structured UBL/MBS payload without inventing an IRN
        $einvCheck = $this->getJson("/api/invoices/{$invoiceId}/einvoice")->assertOk();
        $einvCheck->assertJsonPath('readiness.schema_ready', true)
            ->assertJsonPath('readiness.live_clearance_configured', false)
            ->assertJsonPath('payload_preview.official_clearance', false)
            ->assertJsonPath('payload_preview.irn', null);

        $this->postJson("/api/invoices/{$invoiceId}/einvoice/prepare")
            ->assertOk()
            ->assertJsonPath('invoice.einvoice_status', Invoice::EINVOICE_READY)
            ->assertJsonPath('invoice.einvoice_irn', null);

        // Submitting without live APP endpoint/credentials must refuse honestly (422)
        $this->postJson("/api/invoices/{$invoiceId}/einvoice/submit")
            ->assertStatus(422);

        // Configuring an authorized APP endpoint allows live submission & IRN recording
        Http::fake([
            'https://mbs-sandbox.example.ng/*' => Http::response([
                'irn' => 'MBS-NG-2026-881234',
                'csid' => 'CSID-SIG-ABCDEF',
            ], 200),
        ]);

        $this->putJson("/api/organizations/{$business->uuid}", [
            'name' => $business->name,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5.0,
            'invoice_prefix' => 'INV',
            'einvoice_mode' => 'sandbox',
            'einvoice_provider' => 'nrs_mbs_app',
            'einvoice_endpoint_url' => 'https://mbs-sandbox.example.ng/api/invoices',
            'einvoice_client_id' => 'client_123',
            'einvoice_api_secret' => 'secret_456',
        ])->assertOk();

        $submitRes = $this->postJson("/api/invoices/{$invoiceId}/einvoice/submit")
            ->assertOk();

        $submitRes->assertJsonPath('invoice.einvoice_status', Invoice::EINVOICE_CLEARED)
            ->assertJsonPath('invoice.einvoice_irn', 'MBS-NG-2026-881234');
    }
}
