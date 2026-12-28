<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class InvoicingStandoutFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function createOwnerAndCustomer(): array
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

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Apex Logistics Ltd',
            'company_name' => 'Apex Logistics Ltd',
            'email' => 'ap@apex.ng',
            'phone' => '+2348031112233',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0500',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'subtotal_kobo' => 10000000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 10000000,
            'net_payable_kobo' => 10000000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        return [$user, $business, $customer, $invoice];
    }

    public function test_milestones_view_tracking_credit_notes_and_client_portal_work(): void
    {
        [$user, $business, $customer, $invoice] = $this->createOwnerAndCustomer();
        Sanctum::actingAs($user);

        // 1. Sync 50/50 payment milestones
        $msRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->putJson("/api/invoices/{$invoice->uuid}/milestones", [
                'milestones' => [
                    ['title' => '50% Upfront Deposit', 'percentage' => 50, 'due_date' => now()->toDateString()],
                    ['title' => '50% Final Balance', 'percentage' => 50, 'due_date' => now()->addDays(14)->toDateString()],
                ],
            ]);
        $msRes->assertOk();
        $msRes->assertJsonCount(2, 'milestones');
        $msRes->assertJsonPath('milestones.0.amount_kobo', 5000000);

        // 2. Live public view tracking (and 5-min deduplication from same IP)
        $this->getJson("/api/public/invoices/{$invoice->public_token}")->assertOk();
        $this->getJson("/api/public/invoices/{$invoice->public_token}")->assertOk();
        $invoice->refresh();
        $this->assertSame(1, $invoice->view_count);
        $this->assertNotNull($invoice->last_viewed_at);

        // 3. Issue partial credit note (₦50,000) -> settles first milestone & reduces balance
        $cnRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson("/api/invoices/{$invoice->uuid}/credit-notes", [
                'reason' => 'Returned 5 damaged cartons',
                'amount_kobo' => 5000000,
            ]);
        $cnRes->assertCreated();
        $cnRes->assertJsonPath('invoice.credit_note_total_kobo', 5000000);
        $cnRes->assertJsonPath('invoice.balance_kobo', 5000000);
        $cnRes->assertJsonPath('invoice.milestones.0.status', 'paid');

        // 4. Passwordless Client Statement Portal
        $linkRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson("/api/customers/{$customer->uuid}/portal-link")
            ->assertOk();
        $portalToken = (string) $linkRes->json('portal_token');
        $this->assertNotSame('', $portalToken);

        $portalRes = $this->getJson("/api/public/portal/{$portalToken}")->assertOk();
        $portalRes->assertJsonPath('summary.balance_due_kobo', 5000000);
        $portalRes->assertJsonCount(1, 'invoices');
        $portalRes->assertJsonCount(1, 'credit_notes');
    }

    public function test_snap_to_invoice_extracts_lpo_image_in_ai_draft_and_judith(): void
    {
        config([
            'services.ai.enabled' => true,
            'services.ai.provider' => 'gemini',
            'services.ai.gemini.api_key' => 'test-gemini-key',
            'services.ai.gemini.model' => 'gemini-3.5-flash-lite',
        ]);

        [$user, $business, $customer] = $this->createOwnerAndCustomer();
        Sanctum::actingAs($user);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'document_type' => 'invoice',
                        'customer_id' => $customer->id,
                        'suggested_customer_name' => 'Apex Logistics Ltd',
                        'lpo_number' => 'LPO-9012',
                        'vat_rate' => 7.5,
                        'wht_rate' => 0,
                        'due_in_days' => 14,
                        'items' => [
                            ['description' => 'Haulage Lagos-Abuja', 'quantity' => 2, 'unit_price_kobo' => 15000000, 'tax_treatment' => 'taxable'],
                        ],
                    ])]]],
                ]],
            ], 200),
        ]);

        $file = UploadedFile::fake()->image('lpo.jpg', 400, 400);

        $aiRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->post('/api/invoices/ai/draft', [
                'document' => $file,
            ], ['Accept' => 'application/json']);

        $aiRes->assertOk();
        $aiRes->assertJsonPath('draft.lpo_number', 'LPO-9012');
        $aiRes->assertJsonPath('draft.items.0.unit_price_kobo', 15000000);

        $copilotRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->post('/api/copilot/message', [
                'document' => UploadedFile::fake()->image('lpo2.jpg', 400, 400),
            ], ['Accept' => 'application/json']);

        $copilotRes->assertOk();
        $copilotRes->assertJsonPath('reply.structured_payload.customer_name', 'Apex Logistics Ltd');
    }
}
