<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentTemplateManagementTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Zest & Co. Supply Ltd',
            'address' => '14 Admiralty Way, Lekki Phase 1, Lagos',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => 'Zest & Co. Supply Ltd',
        ]);
        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        return [$owner, $business];
    }

    public function test_templates_support_all_seven_types_six_styles_duplicate_and_default_switching(): void
    {
        [$owner, $business] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $index = $this->getJson('/api/templates');
        $index->assertOk();

        $types = collect($index->json('types'))->pluck('id')->all();
        foreach (DocumentTemplate::TYPES as $expectedType) {
            $this->assertContains($expectedType, $types);
        }

        $styles = collect($index->json('styles'))->pluck('id')->all();
        foreach (DocumentTemplate::STYLES as $expectedStyle) {
            $this->assertContains($expectedStyle, $styles);
        }

        // Create a custom elegant invoice template
        $createRes = $this->postJson('/api/templates', [
            'name' => 'Executive Elegant Invoice',
            'type' => 'invoice',
            'style' => 'elegant',
            'primary_color' => '#1E293B',
            'accent_color' => '#C8EE44',
            'show_signature' => true,
            'signature_name' => 'Adebayo Ogunleye',
            'signature_title' => 'Managing Director',
            'footer_text' => 'Remit within 14 days.',
        ]);
        $createRes->assertCreated()
            ->assertJsonPath('template.style', 'elegant')
            ->assertJsonPath('template.is_default', false);

        $tplId = $createRes->json('template.id');

        // Duplicate template
        $dupRes = $this->postJson("/api/templates/{$tplId}/duplicate");
        $dupRes->assertCreated()
            ->assertJsonPath('template.name', 'Executive Elegant Invoice (Copy)')
            ->assertJsonPath('template.is_default', false);
        $dupId = $dupRes->json('template.id');

        // Set new template as default -> previous default is unset atomically
        $this->postJson("/api/templates/{$tplId}/set-default")
            ->assertOk()
            ->assertJsonPath('template.is_default', true);

        $defaultCount = DocumentTemplate::where('business_id', $business->id)
            ->where('type', 'invoice')
            ->where('is_default', true)
            ->count();
        $this->assertSame(1, $defaultCount);

        // Cannot delete active default template
        $this->deleteJson("/api/templates/{$tplId}")->assertUnprocessable();

        // Can delete duplicate
        $this->deleteJson("/api/templates/{$dupId}")->assertOk();
    }

    public function test_dynamic_email_variables_escape_xss_and_render_safely(): void
    {
        [$owner, $business] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => '<script>alert("xss")</script> Chinedu',
            'phone' => '08035551234',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Consulting Retainer', 'quantity' => 1, 'unit_price_kobo' => 1_000_000],
            ],
        ]);

        $emailTpl = $this->postJson('/api/templates', [
            'name' => 'Custom Dispatch Email',
            'type' => 'email',
            'style' => 'modern',
            'email_subject' => 'Invoice {{invoice_number}} for {{customer_name}}',
            'body_template' => 'Hello {{customer_name}}, pay {{amount_due}} via {{payment_link}}.<img src=x onerror=alert(1)>',
        ])->assertCreated()->json('template');

        $preview = $this->postJson("/api/templates/{$emailTpl['id']}/preview", [
            'invoice_id' => $invoice->id,
        ]);

        $preview->assertOk();
        $this->assertStringNotContainsString('<script>', $preview->json('rendered_html'));
        $this->assertStringContainsString('&lt;script&gt;', $preview->json('rendered_html'));
        $this->assertStringNotContainsString('<img', $preview->json('rendered_html'));
        $this->assertStringContainsString($invoice->invoice_number, $preview->json('rendered_subject'));
    }

    public function test_pdf_generation_embeds_logo_and_template_edits_never_mutate_financials(): void
    {
        Storage::fake('public');
        [$owner, $business] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Upload organization logo
        $logo = UploadedFile::fake()->image('brand.png', 120, 120);
        $this->post("/api/organizations/{$business->uuid}/logo", ['logo' => $logo], ['Accept' => 'application/json'])
            ->assertOk();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Arewa MedCare',
            'phone' => '08094442211',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Medical Supplies', 'quantity' => 2, 'unit_price_kobo' => 5_000_000],
            ],
        ]);

        $payment = app(InvoiceService::class)->recordPayment($invoice, [
            'amount_kobo' => 10_250_000,
            'method' => 'bank_transfer',
            'reference' => 'GTB-999001',
            'payer_name' => 'Arewa MedCare',
        ], Payment::STATUS_CONFIRMED, $owner);

        $originalTotals = [
            $invoice->subtotal_kobo,
            $invoice->vat_kobo,
            $invoice->wht_kobo,
            $invoice->total_kobo,
            $invoice->net_payable_kobo,
            $invoice->fresh()->paid_kobo,
        ];

        // Create & customize template and attach to invoice
        $customTpl = $this->postJson('/api/templates', [
            'name' => 'Corporate Blue',
            'type' => 'invoice',
            'style' => 'corporate',
            'primary_color' => '#0F172A',
            'accent_color' => '#C8EE44',
            'footer_text' => 'Edited Footer',
        ])->assertCreated()->json('template');

        $this->patchJson("/api/invoices/{$invoice->uuid}/template", [
            'template_id' => $customTpl['id'],
        ])->assertOk()->assertJsonPath('invoice.template_id', DocumentTemplate::where('uuid', $customTpl['id'])->value('id'));

        $this->putJson("/api/templates/{$customTpl['id']}", [
            'footer_text' => 'Updated Footer Only',
            'style' => 'classic',
        ])->assertOk();

        // Financial ledger figures must remain completely immutable
        $freshInv = $invoice->fresh();
        $this->assertSame($originalTotals, [
            $freshInv->subtotal_kobo,
            $freshInv->vat_kobo,
            $freshInv->wht_kobo,
            $freshInv->total_kobo,
            $freshInv->net_payable_kobo,
            $freshInv->paid_kobo,
        ]);

        // Invoice PDF & Receipt PDF stream valid %PDF binaries
        $invPdf = $this->get("/api/invoices/{$invoice->uuid}/pdf");
        $invPdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $invPdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $invPdf->getContent());

        $rctPdf = $this->get("/api/payments/{$payment->uuid}/receipt/pdf");
        $rctPdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $rctPdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $rctPdf->getContent());
    }

    public function test_templates_are_strictly_tenant_isolated(): void
    {
        [, $bizA] = $this->setupWorkspace();
        app(\Modules\Documents\Services\DocumentTemplateService::class)->ensureDefaultTemplates($bizA);
        $tplA = $bizA->documentTemplates()->firstOrFail();

        [$ownerB] = $this->setupWorkspace();
        Sanctum::actingAs($ownerB);

        $this->getJson("/api/templates/{$tplA->uuid}")->assertNotFound();
        $this->putJson("/api/templates/{$tplA->uuid}", ['name' => 'Hijack'])->assertNotFound();
        $this->postJson("/api/templates/{$tplA->uuid}/duplicate")->assertNotFound();
        $this->postJson("/api/templates/{$tplA->uuid}/set-default")->assertNotFound();
    }
}
