<?php

namespace Tests\Feature;

use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvoiceQuoteProformaWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $name = 'Acme Industrial Supplies Ltd'): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'email' => 'billing@acme.ng',
            'bank_name' => 'Zenith Bank',
            'account_number' => '1012345678',
            'account_name' => $name,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5.0,
            'invoice_prefix' => 'INV',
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
            'name' => 'Adebayo Okafor',
            'company_name' => 'Lagos Logistics Plc',
            'email' => 'ap@lagoslogistics.ng',
            'phone' => '+2348011112222',
            'payment_terms_days' => 14,
        ]);

        return [$owner, $business, $customer];
    }

    public function test_catalog_items_crud_and_tenant_isolation(): void
    {
        [$ownerA] = $this->setupWorkspace('Tenant A Ltd');
        [$ownerB] = $this->setupWorkspace('Tenant B Ltd');

        Sanctum::actingAs($ownerA);
        $createRes = $this->postJson('/api/catalog-items', [
            'type' => 'service',
            'name' => 'Diesel Generator Maintenance',
            'sku' => 'SRV-GEN-01',
            'unit' => 'visit',
            'unit_price_kobo' => 150_000_00,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('catalog_item.name', 'Diesel Generator Maintenance')
            ->assertJsonPath('catalog_item.unit_price_kobo', 150_000_00);

        $itemId = $createRes->json('catalog_item.id');

        $this->getJson('/api/catalog-items')
            ->assertOk()
            ->assertJsonCount(1, 'catalog_items');

        $this->putJson("/api/catalog-items/{$itemId}", [
            'unit_price_kobo' => 175_000_00,
        ])->assertOk()->assertJsonPath('catalog_item.unit_price_kobo', 175_000_00);

        // Tenant B cannot view, edit, or delete Tenant A's catalog item
        Sanctum::actingAs($ownerB);
        $this->getJson('/api/catalog-items')
            ->assertOk()
            ->assertJsonCount(0, 'catalog_items');

        $this->putJson("/api/catalog-items/{$itemId}", ['unit_price_kobo' => 100])->assertNotFound();
        $this->deleteJson("/api/catalog-items/{$itemId}")->assertNotFound();
    }

    public function test_invoice_calculations_with_discounts_vat_wht_lpo_and_email_delivery(): void
    {
        Mail::fake();
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $catalogRes = $this->postJson('/api/catalog-items', [
            'type' => 'product',
            'name' => 'Industrial Valve Pack',
            'unit_price_kobo' => 100_000_00,
        ])->assertStatus(201);
        $catalogId = $catalogRes->json('catalog_item.id');

        // Line 1: 2 * 100,000 - 20,000 line disc = 180,000 NGN (18,000,000 kobo)
        // Line 2: 1 * 20,000 = 20,000 NGN (2,000,000 kobo)
        // Subtotal = 200,000 NGN (20,000,000 kobo)
        // Document discount 10% = 20,000 NGN (2,000,000 kobo)
        // Taxable subtotal = 180,000 NGN (18,000,000 kobo)
        // VAT 7.5% = 13,500 NGN (1,350,000 kobo)
        // WHT 5.0% = 9,000 NGN (900,000 kobo)
        // Net Payable = 180,000 + 13,500 - 9,000 = 184,500 NGN (18,450,000 kobo)
        $res = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'lpo_number' => 'LPO-NG-2026-77',
            'internal_approval_ref' => 'APR-FIN-88',
            'payment_instructions' => 'Pay directly to Zenith Account 1012345678 referencing LPO-NG-2026-77.',
            'mark_sent' => true,
            'items' => [
                [
                    'catalog_item_id' => $catalogId,
                    'description' => 'Industrial Valve Pack',
                    'quantity' => 2,
                    'unit_price_kobo' => 100_000_00,
                    'discount_kobo' => 20_000_00,
                ],
                [
                    'description' => 'Calibration Fee',
                    'quantity' => 1,
                    'unit_price_kobo' => 20_000_00,
                ],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('invoice.document_type', Invoice::DOC_INVOICE)
            ->assertJsonPath('invoice.subtotal_kobo', 20_000_000)
            ->assertJsonPath('invoice.discount_kobo', 2_000_000)
            ->assertJsonPath('invoice.taxable_subtotal_kobo', 18_000_000)
            ->assertJsonPath('invoice.vat_kobo', 1_350_000)
            ->assertJsonPath('invoice.wht_kobo', 900_000)
            ->assertJsonPath('invoice.net_payable_kobo', 18_450_000)
            ->assertJsonPath('invoice.lpo_number', 'LPO-NG-2026-77')
            ->assertJsonPath('invoice.internal_approval_ref', 'APR-FIN-88');

        $invoiceId = $res->json('invoice.id');
        $oldToken = $res->json('invoice.public_token');
        $this->assertStringStartsWith('INV-', $res->json('invoice.invoice_number'));

        // Email delivery with PDF attachment
        $emailRes = $this->postJson("/api/invoices/{$invoiceId}/email", [
            'recipient_email' => 'ap@lagoslogistics.ng',
        ])->assertOk()->assertJsonPath('email_sent', true);

        Mail::assertSent(InvoiceEmailMail::class, function (InvoiceEmailMail $mail) {
            return $mail->hasTo('ap@lagoslogistics.ng')
                && count($mail->attachments()) === 1;
        });

        // PDF renders validly
        $pdfRes = $this->get("/api/invoices/{$invoiceId}/pdf");
        $pdfRes->assertOk();
        $this->assertSame('application/pdf', $pdfRes->headers->get('Content-Type'));

        // Share link rotation invalidates old public token
        $this->getJson("/api/public/invoices/{$oldToken}")->assertOk();

        $rotateRes = $this->postJson("/api/invoices/{$invoiceId}/regenerate-link")
            ->assertOk();
        $newToken = $rotateRes->json('invoice.public_token');

        $this->assertNotSame($oldToken, $newToken);
        $this->getJson("/api/public/invoices/{$oldToken}")->assertNotFound();
        $this->getJson("/api/public/invoices/{$newToken}")->assertOk();

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'invoice.emailed')
                ->exists()
        );
    }

    public function test_quotation_and_proforma_workflow_approval_rejection_and_one_click_conversion(): void
    {
        Mail::fake();
        [$owner, $business, $customer] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Create a quotation and a proforma
        $qRes = $this->postJson('/api/quotes', [
            'customer_id' => $customer->id,
            'document_type' => 'quotation',
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-10',
            'discount_type' => 'fixed',
            'discount_kobo' => 10_000_00,
            'vat_rate' => 7.5,
            'wht_rate' => 0,
            'lpo_number' => 'LPO-EST-44',
            'items' => [
                [
                    'description' => 'Warehouse Shelving System',
                    'quantity' => 5,
                    'unit_price_kobo' => 50_000_00,
                ],
            ],
        ])->assertStatus(201);

        $quoteId = $qRes->json('quote.id');
        $this->assertStringStartsWith('QTN-', $qRes->json('quote.invoice_number'));

        $pRes = $this->postJson('/api/quotes', [
            'customer_id' => $customer->id,
            'document_type' => 'proforma',
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-12',
            'vat_rate' => 7.5,
            'wht_rate' => 0,
            'items' => [
                [
                    'description' => 'Cold Room Compressor Unit',
                    'quantity' => 1,
                    'unit_price_kobo' => 400_000_00,
                ],
            ],
        ])->assertStatus(201);

        $proformaId = $pRes->json('quote.id');
        $this->assertStringStartsWith('PRF-', $pRes->json('quote.invoice_number'));

        // Quotations & Proformas MUST NOT appear in live receivables or customer billed totals prior to conversion
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('metrics.total_receivables_kobo', 0)
            ->assertJsonPath('metrics.open_invoices_count', 0);

        $this->getJson('/api/customers')
            ->assertOk()
            ->assertJsonPath('customers.0.total_billed_kobo', 0);

        // Cannot record payment directly against a quotation
        $this->postJson("/api/invoices/{$quoteId}/payments", [
            'amount_kobo' => 50_000_00,
            'method' => 'bank_transfer',
        ])->assertStatus(422);

        // Send quote with PDF email, then approve
        $this->postJson("/api/quotes/{$quoteId}/send", ['send_email' => true])
            ->assertOk()
            ->assertJsonPath('quote.approval_status', Invoice::APPROVAL_SENT)
            ->assertJsonPath('email_sent', true);

        Mail::assertSent(InvoiceEmailMail::class);

        $this->postJson("/api/quotes/{$quoteId}/approve", [
            'internal_approval_ref' => 'MD-APR-2026',
        ])->assertOk()
            ->assertJsonPath('quote.approval_status', Invoice::APPROVAL_APPROVED)
            ->assertJsonPath('quote.internal_approval_ref', 'MD-APR-2026');

        // Reject proforma and verify rejected proforma cannot be converted
        $this->postJson("/api/quotes/{$proformaId}/reject", [
            'rejected_reason' => 'Client chose alternative capacity spec.',
        ])->assertOk()
            ->assertJsonPath('quote.approval_status', Invoice::APPROVAL_REJECTED);

        $this->postJson("/api/quotes/{$proformaId}/convert")->assertStatus(422);

        // Convert approved quotation into a formal invoice (one click)
        $convertRes = $this->postJson("/api/quotes/{$quoteId}/convert")
            ->assertStatus(201);

        $convertedInvoiceId = $convertRes->json('invoice.id');
        $this->assertStringStartsWith('INV-', $convertRes->json('invoice.invoice_number'));
        $this->assertSame(Invoice::where('uuid', $quoteId)->value('id'), $convertRes->json('invoice.source_quote_id'));
        $this->assertSame(Invoice::STATUS_SENT, $convertRes->json('invoice.status'));
        $this->assertSame(
            $qRes->json('quote.net_payable_kobo'),
            $convertRes->json('invoice.net_payable_kobo')
        );

        // Original quotation preserved and linked bidirectionally
        $this->getJson("/api/quotes/{$quoteId}")
            ->assertOk()
            ->assertJsonPath('quote.approval_status', Invoice::APPROVAL_CONVERTED)
            ->assertJsonPath('quote.converted_invoice_id', Invoice::where('uuid', $convertedInvoiceId)->value('id'));

        // Duplicate conversion is strictly blocked
        $this->postJson("/api/quotes/{$quoteId}/convert")->assertStatus(422);

        // Now receivables include ONLY the converted invoice
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('metrics.total_receivables_kobo', $convertRes->json('invoice.net_payable_kobo'))
            ->assertJsonPath('metrics.open_invoices_count', 1);

        // Invoice listing defaults to formal invoices (does not mix quotes)
        $this->getJson('/api/invoices')
            ->assertOk()
            ->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.id', $convertedInvoiceId);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'quote.converted')
                ->exists()
        );
    }
}
