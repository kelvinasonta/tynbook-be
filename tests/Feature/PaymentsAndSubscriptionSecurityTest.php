<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class PaymentsAndSubscriptionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createOwnerAndWorkspace(array $bizOverrides = []): array
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'plan' => 'starter']);
        $business = Business::create([
            'name' => $bizOverrides['name'] ?? 'PaySafe Ops Ltd',
            'email' => $bizOverrides['email'] ?? 'ops@paysafe.ng',
            'owner_id' => $user->id,
            'status' => 'active',
            'plan' => 'starter',
            'currency' => 'NGN',
            ...$bizOverrides,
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
        $user->update(['active_business_id' => $business->id]);

        return [$user, $business];
    }

    public function test_plan_locked_workspace_can_load_billing_checkout_and_verify_upgrade_to_unlock(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_platform_sub',
            'services.paystack.public_key' => 'pk_test_platform_sub',
        ]);

        [$user, $biz1] = $this->createOwnerAndWorkspace(['name' => 'Org One']);
        $biz2 = Business::create([
            'name' => 'Org Two Locked',
            'email' => 'ops2@paysafe.ng',
            'owner_id' => $user->id,
            'status' => 'plan_locked',
            'plan' => 'starter',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($biz2);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($biz2);
        $r2 = $roles->resolveRole($biz2, 'owner');
        $biz2->users()->attach($user->id, ['role' => 'owner', 'role_id' => $r2?->id, 'status' => 'active']);
        $user->update(['active_business_id' => $biz2->id]);

        Sanctum::actingAs($user);

        // Plan-locked workspace should still be able to view /api/billing instead of 402 deadlock
        $this->withHeader('X-Organization-Id', $biz2->uuid)
            ->getJson('/api/billing')
            ->assertOk();

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/ent-unlock'],
            ], 200),
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 4500000,
                    'currency' => 'NGN',
                ],
            ], 200),
        ]);

        $checkoutRes = $this->withHeader('X-Organization-Id', $biz2->uuid)
            ->postJson('/api/billing/checkout', [
                'plan' => 'enterprise',
                'billing_cycle' => 'monthly',
                'provider' => 'paystack',
            ])
            ->assertCreated();

        $ref = (string) $checkoutRes->json('reference');

        $this->withHeader('X-Organization-Id', $biz2->uuid)
            ->postJson('/api/billing/verify', ['reference' => $ref])
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');

        $this->assertSame('active', $biz2->fresh()->status);
        $this->assertSame('enterprise', $biz2->fresh()->plan);
        $this->assertSame('enterprise', $biz1->fresh()->plan);
    }

    public function test_webhooks_block_cross_currency_arbitrage_and_allow_matching_invoice_currency(): void
    {
        config(['services.paystack.secret_key' => 'sk_test_platform_currency']);
        [$user, $business] = $this->createOwnerAndWorkspace([
            'currency' => 'USD',
            'plan' => 'enterprise',
            'bachs_webhook_secret' => 'whsec_usd_bachs',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Global Corp',
            'email' => 'ap@global.example',
            'phone' => '+2348030009999',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-USD1',
            'public_token' => bin2hex(random_bytes(16)),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 100000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 100000,
            'net_payable_kobo' => 100000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        // 1. NGN Paystack webhook must NOT pay a USD invoice
        $paystackBody = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK-NGN-ARBITRAGE',
                'amount' => 100000,
                'currency' => 'NGN',
                'customer' => ['email' => 'ap@global.example'],
                'metadata' => ['invoice_token' => $invoice->public_token],
            ],
        ]);
        $paystackSig = hash_hmac('sha512', (string) $paystackBody, 'sk_test_platform_currency');

        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $paystackSig,
        ], (string) $paystackBody)->assertStatus(422);

        $this->assertSame(0, (int) $invoice->fresh()->paid_kobo);

        // 2. NGN Bachs webhook must NOT pay a USD invoice
        $bachsNgn = json_encode([
            'event' => 'collection.succeeded',
            'data' => [
                'reference' => 'BCH-NGN-ARBITRAGE',
                'amount' => 100000,
                'currency' => 'NGN',
                'metadata' => ['invoice_token' => $invoice->public_token],
            ],
        ]);
        $this->call('POST', '/api/webhooks/bachs', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BACHS_SIGNATURE' => hash_hmac('sha256', (string) $bachsNgn, 'whsec_usd_bachs'),
        ], (string) $bachsNgn)->assertStatus(422);

        // 3. Matching USD Bachs webhook succeeds
        $bachsUsd = json_encode([
            'event' => 'collection.succeeded',
            'data' => [
                'reference' => 'BCH-USD-VALID',
                'amount' => 100000,
                'currency' => 'USD',
                'metadata' => ['invoice_token' => $invoice->public_token],
            ],
        ]);
        $this->call('POST', '/api/webhooks/bachs', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BACHS_SIGNATURE' => hash_hmac('sha256', (string) $bachsUsd, 'whsec_usd_bachs'),
        ], (string) $bachsUsd)->assertOk()->assertJsonPath('status', 'processed');

        $this->assertSame(100000, (int) $invoice->fresh()->paid_kobo);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_paystack_webhook_rejects_starter_downgrade_spoof_and_honors_annual_renewal(): void
    {
        $secret = 'sk_test_platform_sub_sec';
        config(['services.paystack.secret_key' => $secret]);

        [$user, $business] = $this->createOwnerAndWorkspace(['plan' => 'enterprise']);
        $user->update(['plan' => 'enterprise']);

        // 1. Starter metadata spoof must NOT reset an enterprise plan
        $spoofBody = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK-SPOOF-STARTER',
                'amount' => 100,
                'currency' => 'NGN',
                'customer' => ['customer_code' => 'CUS_123'],
                'metadata' => [
                    'purpose' => 'saas_subscription',
                    'business_id' => $business->id,
                    'plan' => 'starter',
                ],
            ],
        ]);
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', (string) $spoofBody, $secret),
        ], (string) $spoofBody)->assertStatus(404);
        $this->assertSame('enterprise', $business->fresh()->plan);

        // 2. Annual renewal webhook stores billing_period = annual and requires full annual amount
        $annualBody = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK-ANNUAL-RENEW',
                'amount' => 45000000,
                'currency' => 'NGN',
                'customer' => ['customer_code' => 'CUS_ANNUAL'],
                'metadata' => [
                    'purpose' => 'saas_subscription',
                    'business_id' => $business->id,
                    'plan' => 'enterprise',
                    'billing_cycle' => 'annual',
                ],
            ],
        ]);
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', (string) $annualBody, $secret),
        ], (string) $annualBody)->assertOk();

        $subPay = SubscriptionPayment::where('reference', 'PSK-ANNUAL-RENEW')->firstOrFail();
        $this->assertSame('annual', $subPay->billing_period);
        $this->assertTrue($business->fresh()->plan_renews_at->gt(now()->addMonths(10)));
    }

    public function test_copilot_session_reset_preserves_chat_history_rows_for_audit_compliance(): void
    {
        config()->set('features.copilot', true);
        [$user, $business] = $this->createOwnerAndWorkspace(['plan' => 'growth']);
        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'How much have I made?'])
            ->assertOk();

        $this->assertDatabaseHas('copilot_messages', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'content' => 'How much have I made?',
        ]);

        // Reset clears active UI thread
        $resetRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->deleteJson('/api/copilot/session')
            ->assertOk();
        $this->assertCount(0, (array) $resetRes->json('messages'));

        // Archived chat messages MUST still remain retained in DB
        $this->assertDatabaseHas('copilot_messages', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'content' => 'How much have I made?',
        ]);
    }
}
