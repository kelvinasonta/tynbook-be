<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollectNgTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_business_and_default_chaser_rules(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Kemi Adeyemi',
            'email' => 'kemi@lagostrading.ng',
            'password' => 'secret1234',
            'business_name' => 'Lagos Trading Co.',
            'bank_name' => 'Zenith Bank',
            'account_number' => '1012345678',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['requires_verification', 'verification_token', 'message', 'user', 'business']);

        $businessId = $response->json('business.id');
        $this->assertDatabaseCount('chaser_rules', 4);
        $this->assertDatabaseHas('businesses', [
            'uuid' => $businessId,
            'name' => 'Lagos Trading Co.',
        ]);
    }

    public function test_invoice_calculates_vat_and_wht_in_kobo_and_handles_partial_and_full_payments(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Apex Logistics',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 5.0,
        ]);
        $business->users()->attach($user->id, ['role' => 'owner']);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ibrahim Musa',
            'phone' => '08031112222',
        ]);

        Sanctum::actingAs($user);

        // 2 * ₦50,000 (5,000,000 kobo) = ₦100,000 (10,000,000 kobo)
        // VAT 7.5% = 750,000 kobo | WHT 5% = 500,000 kobo
        // Total = 10,750,000 kobo | Net Payable = 10,250,000 kobo
        $invRes = $this->postJson('/api/invoices', [
            'customer_id' => $customer->id,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'items' => [
                [
                    'description' => 'Haulage Service Lagos -> Abuja',
                    'quantity' => 2,
                    'unit_price_kobo' => 5_000_000,
                ],
            ],
        ]);

        $invRes->assertCreated();
        $invoiceId = $invRes->json('invoice.id');
        $this->assertSame(10_000_000, $invRes->json('invoice.subtotal_kobo'));
        $this->assertSame(750_000, $invRes->json('invoice.vat_kobo'));
        $this->assertSame(500_000, $invRes->json('invoice.wht_kobo'));
        $this->assertSame(10_250_000, $invRes->json('invoice.net_payable_kobo'));

        // Partial payment of ₦40,000 (4,000,000 kobo)
        $pay1 = $this->postJson("/api/invoices/{$invoiceId}/payments", [
            'amount_kobo' => 4_000_000,
            'method' => 'bank_transfer',
            'reference' => 'GTB-001',
        ]);
        $pay1->assertCreated();
        $this->assertSame(Invoice::STATUS_PARTIAL, $pay1->json('invoice.status'));
        $this->assertSame(6_250_000, $pay1->json('invoice.balance_kobo'));

        // Remaining payment
        $pay2 = $this->postJson("/api/invoices/{$invoiceId}/payments", [
            'amount_kobo' => 6_250_000,
            'method' => 'paystack',
            'reference' => 'PSK-002',
        ]);
        $pay2->assertCreated();
        $this->assertSame(Invoice::STATUS_PAID, $pay2->json('invoice.status'));
        $this->assertSame(0, $pay2->json('invoice.balance_kobo'));
    }

    public function test_public_transfer_proof_and_owner_verification_flow(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'NaijaTech Supplies',
        ]);
        $business->users()->attach($user->id, ['role' => 'owner']);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ada Obi',
            'phone' => '08059990000',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-2026-0001',
            'public_token' => 'testtoken1234567890',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 500_000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        // Unauthenticated customer submits transfer proof
        $proofRes = $this->postJson('/api/public/invoices/testtoken1234567890/transfer-proof', [
            'amount_kobo' => 500_000,
            'payer_name' => 'Ada Obi',
            'reference' => 'OPAY-998877',
        ]);
        $proofRes->assertCreated();
        $paymentId = $proofRes->json('payment.id');
        $this->assertSame(Payment::STATUS_PENDING, $proofRes->json('payment.status'));
        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);

        // Business owner verifies payment
        Sanctum::actingAs($user);
        $verifyRes = $this->postJson("/api/payments/{$paymentId}/verify", ['approve' => true]);
        $verifyRes->assertOk();
        $this->assertSame(Payment::STATUS_CONFIRMED, $verifyRes->json('payment.status'));
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_tenant_isolation_blocks_cross_business_access(): void
    {
        $ownerA = User::factory()->create();
        $bizA = Business::create(['owner_id' => $ownerA->id, 'name' => 'Biz A']);
        $bizA->users()->attach($ownerA->id, ['role' => 'owner']);
        $custA = Customer::create(['business_id' => $bizA->id, 'name' => 'Secret Client', 'phone' => '08010000000']);

        $ownerB = User::factory()->create();
        $bizB = Business::create(['owner_id' => $ownerB->id, 'name' => 'Biz B']);
        $bizB->users()->attach($ownerB->id, ['role' => 'owner']);

        Sanctum::actingAs($ownerB);
        $this->getJson("/api/customers/{$custA->uuid}")->assertNotFound();
    }

    public function test_automated_chasers_deduplicate_per_invoice_and_rule(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['owner_id' => $user->id, 'name' => 'Chaser Biz']);
        $business->users()->attach($user->id, ['role' => 'owner']);

        $chaserService = app(ChaserService::class);
        $chaserService->seedDefaultRules($business);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Debtor',
            'email' => 'debtor@example.com',
            'phone' => '08030000000',
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-2026-0099',
            'public_token' => 'chasertoken99',
            'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'subtotal_kobo' => 1_000_000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 1_000_000,
            'net_payable_kobo' => 1_000_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        $firstRun = $chaserService->runAutomatedChasers($business);
        $secondRun = $chaserService->runAutomatedChasers($business);

        $this->assertGreaterThan(0, $firstRun);
        $this->assertSame(0, $secondRun);
    }

    public function test_disputed_invoice_pauses_automated_chasers_and_wht_credit_note_is_audited(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['owner_id' => $user->id, 'name' => 'Dispute Biz']);
        $business->users()->attach($user->id, ['role' => 'owner']);

        $chaserService = app(ChaserService::class);
        $chaserService->seedDefaultRules($business);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Corp Client', 'phone' => '08030001111']);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-2026-0100',
            'public_token' => 'disputetoken100',
            'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'subtotal_kobo' => 1_000_000,
            'vat_rate' => 7.5,
            'vat_kobo' => 75_000,
            'wht_rate' => 5.0,
            'wht_kobo' => 50_000,
            'total_kobo' => 1_075_000,
            'net_payable_kobo' => 1_025_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_OVERDUE,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/invoices/{$invoice->uuid}/dispute", [
            'is_disputed' => true,
            'dispute_reason' => 'Awaiting signed waybill',
        ])->assertOk()->assertJsonPath('invoice.is_disputed', true);

        // Chaser must skip disputed invoice
        $this->assertSame(0, $chaserService->runAutomatedChasers($business));

        // Record WHT credit note & verify audit log
        $this->postJson("/api/invoices/{$invoice->uuid}/wht-credit-note", [
            'wht_credit_note_number' => 'FIRS-WHT-2026-8812',
        ])->assertOk()->assertJsonPath('invoice.wht_credit_note_number', 'FIRS-WHT-2026-8812');

        $this->getJson('/api/audit-logs')
            ->assertOk()
            ->assertJsonFragment(['action' => 'invoice.wht_credit_note_recorded']);
    }

    public function test_paystack_webhook_verifies_hmac_signature_and_is_idempotent(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Webhook Biz',
            'paystack_secret_key' => 'sk_test_tynbook_secret_123',
        ]);
        $business->users()->attach($user->id, ['role' => 'owner']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Paystack Buyer', 'phone' => '08031230000']);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-2026-0200',
            'public_token' => 'psk_token_200',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 500_000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK_REF_9001',
                'amount' => 500_000,
                'customer' => ['email' => 'buyer@example.ng'],
                'metadata' => ['invoice_token' => 'psk_token_200'],
            ],
        ]);

        // Bad signature rejected
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => 'invalid_sig',
        ], $payload)->assertUnauthorized();

        // Valid signature settles invoice
        $validSig = hash_hmac('sha512', $payload, 'sk_test_tynbook_secret_123');
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $validSig,
        ], $payload)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);

        // Duplicate webhook is idempotent
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $validSig,
        ], $payload)->assertOk()->assertJson(['status' => 'already_processed']);
    }

    public function test_saas_plan_entitlements_and_team_invites(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Starter Biz',
            'plan' => 'starter',
        ]);
        $business->users()->attach($user->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        // Starter plan allows 1 member (the owner), so inviting a 2nd fails with 402
        $this->postJson('/api/team/invite', [
            'name' => 'Finance Staff',
            'email' => 'finance@starterbiz.ng',
            'role' => 'finance',
        ])->assertStatus(402);

        // Upgrade to Business unlocks team invites
        app(\Modules\Subscription\Services\EntitlementService::class)->applyOwnerSubscriptionState($user, [
            'plan' => 'business',
            'plan_expires_at' => now()->addMonth(),
        ], $business);

        $this->postJson('/api/team/invite', [
            'name' => 'Finance Staff',
            'email' => 'finance@starterbiz.ng',
            'role' => 'finance',
        ])->assertCreated()->assertJsonPath('member.role', 'finance');

        // CSV Export works
        $this->get('/api/invoices/export/csv')->assertOk();
    }
}
