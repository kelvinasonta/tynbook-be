<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class MistakeGuardAndInteractiveQuoteTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspaceAndCustomer(): array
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
            'name' => 'Dangote Cement',
            'company_name' => 'Dangote Cement Plc',
            'email' => 'ap@dangote.ng',
            'phone' => '+2348031112244',
        ]);

        return [$user, $business, $customer];
    }

    public function test_smart_guard_flags_duplicate_and_price_anomaly_and_allows_confirmed_override(): void
    {
        [$user, $business, $customer] = $this->createWorkspaceAndCustomer();
        Sanctum::actingAs($user);

        // Seed 2 prior sent invoices (~₦100,000 each)
        foreach (['INV-2026-0001', 'INV-2026-0002'] as $num) {
            Invoice::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'document_type' => Invoice::DOC_INVOICE,
                'invoice_number' => $num,
                'public_token' => bin2hex(random_bytes(16)),
                'issue_date' => now()->subDays(2)->toDateString(),
                'due_date' => now()->addDays(12)->toDateString(),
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
        }

        // Draft an identical duplicate ₦100,000 invoice
        $dupDraft = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0003',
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
            'status' => Invoice::STATUS_DRAFT,
        ]);

        // Guard check flags duplicate
        $checkRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson("/api/invoices/{$dupDraft->uuid}/guard-check")
            ->assertOk();
        $checkRes->assertJsonPath('has_warnings', true);
        $checkRes->assertJsonPath('warnings.0.code', 'duplicate_invoice');

        // Sending without confirm_warnings returns 409 mistake_guard_warning
        $blockedSend = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson("/api/invoices/{$dupDraft->uuid}/send", [])
            ->assertStatus(409);
        $blockedSend->assertJsonPath('code', 'mistake_guard_warning');

        // Sending with confirm_warnings: true succeeds
        $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson("/api/invoices/{$dupDraft->uuid}/send", ['confirm_warnings' => true])
            ->assertOk();
        $this->assertSame(Invoice::STATUS_SENT, $dupDraft->fresh()->status);

        // Draft a 4x anomaly (₦400,000 vs ₦100,000 avg)
        $highDraft = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-0004',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'subtotal_kobo' => 40000000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 40000000,
            'net_payable_kobo' => 40000000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_DRAFT,
        ]);

        $highRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson("/api/invoices/{$highDraft->uuid}/guard-check")
            ->assertOk();
        $highRes->assertJsonPath('warnings.0.code', 'price_anomaly_high');
    }

    public function test_interactive_quote_addons_counter_offer_and_esign_conversion_work(): void
    {
        [$user, $business, $customer] = $this->createWorkspaceAndCustomer();
        Sanctum::actingAs($user);

        // 1. Create quote with 1 core item (₦100,000) and 1 optional add-on (₦25,000, initially unselected)
        $createRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/quotes', [
                'customer_id' => $customer->id,
                'document_type' => Invoice::DOC_QUOTATION,
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(14)->toDateString(),
                'vat_rate' => 0,
                'items' => [
                    [
                        'description' => 'ERP Onboarding',
                        'quantity' => 1,
                        'unit_price_kobo' => 10000000,
                        'tax_treatment' => 'exempt',
                        'is_optional' => false,
                        'is_selected' => true,
                    ],
                    [
                        'description' => '12-Month Priority Support',
                        'quantity' => 1,
                        'unit_price_kobo' => 2500000,
                        'tax_treatment' => 'exempt',
                        'is_optional' => true,
                        'is_selected' => false,
                    ],
                ],
            ])
            ->assertCreated();

        $token = (string) $createRes->json('quote.public_token');
        $optionalItemId = (int) $createRes->json('quote.items.1.id');
        $this->assertSame(10000000, (int) $createRes->json('quote.net_payable_kobo'));

        // 2. Client selects optional add-on -> total updates to ₦125,000
        $optRes = $this->postJson("/api/public/invoices/{$token}/quote-options", [
            'selected_item_ids' => [$optionalItemId],
        ])->assertOk();
        $this->assertSame(12500000, (int) $optRes->json('invoice.net_payable_kobo'));

        // 3. Client submits a counter-offer / adjustment note
        $counterRes = $this->postJson("/api/public/invoices/{$token}/quote-counter", [
            'notes' => 'Can we start next Monday with 15-day terms?',
        ])->assertOk();
        $counterRes->assertJsonPath('invoice.counter_offer_status', 'pending');

        // 4. Client e-signs and accepts -> quote converts to an active sent Invoice
        $acceptRes = $this->postJson("/api/public/invoices/{$token}/quote-accept", [
            'signature_name' => 'Aliko Dangote',
            'signature_title' => 'Procurement Director',
            'lpo_number' => 'LPO-DG-881',
            'auto_convert' => true,
        ])->assertOk();

        $acceptRes->assertJsonPath('invoice.accepted_signature_name', 'Aliko Dangote');
        $acceptRes->assertJsonPath('invoice.approval_status', 'converted');
        $this->assertNotEmpty($acceptRes->json('converted_invoice.public_token'));
    }
}
