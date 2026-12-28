<?php

namespace Tests\Feature;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Auth\Models\User;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaystackBillingTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $plan = 'starter', array $bizOverrides = []): array
    {
        $normalizedPlan = $plan === 'growth' ? 'business' : $plan;
        $owner = User::factory()->create([
            'plan' => $normalizedPlan,
            'subscription_status' => 'active',
        ]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Acme Collect Nigeria Ltd',
            'email' => 'billing@acme.ng',
            'plan' => $normalizedPlan,
            'subscription_status' => 'active',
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

        return [$owner, $business];
    }

    private function configurePaystack(string $secret = 'sk_test_mock'): void
    {
        config([
            'services.payment_provider' => 'paystack',
            'services.paystack.secret_key' => $secret,
            'services.paystack.public_key' => 'pk_test_mock',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.growth_plan_code' => 'PLN_growth_mock',
            'services.paystack.business_plan_code' => 'PLN_business_mock',
            'billing.grace_period_days' => 5,
        ]);
    }

    private function signedWebhookCall(array $payload, string $secret): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha512', $raw, $secret);

        return $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $raw);
    }

    public function test_unconfigured_and_configured_paystack_reject_direct_paid_subscribe(): void
    {
        // Unconfigured gateway blocks direct paid subscribe (503) and checkout (503)
        config(['services.paystack.secret_key' => '']);
        [$unconfiguredOwner, $unconfiguredBiz] = $this->setupWorkspace('starter');
        Sanctum::actingAs($unconfiguredOwner);

        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('paystack_configured', false);

        $this->postJson('/api/billing/subscribe', ['plan' => 'growth'])
            ->assertStatus(503);

        $this->postJson('/api/billing/checkout', ['plan' => 'growth'])
            ->assertStatus(503);

        $this->assertSame('starter', $unconfiguredBiz->fresh()->plan);

        // Configured Paystack mode rejects direct paid subscribe (422)
        $this->configurePaystack('sk_test_mock');
        [$liveOwner, $liveBiz] = $this->setupWorkspace('starter');
        Sanctum::actingAs($liveOwner);

        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('paystack_configured', true);

        $this->postJson('/api/billing/subscribe', ['plan' => 'growth'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Use Paystack checkout to activate paid plans.');

        $this->postJson('/api/billing/subscribe', ['plan' => 'business'])
            ->assertStatus(422);

        $this->assertSame('starter', $liveBiz->fresh()->plan);
    }

    public function test_checkout_and_verify_activate_plan_set_dates_and_write_audit_logs(): void
    {
        $this->configurePaystack('sk_test_mock');

        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/mock_auth_123',
                    'access_code' => 'acc_mock_123',
                    'reference' => 'CNG-SUB-IGNORED',
                ],
            ], 200),
            'https://api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'amount' => 1_500_000,
                    'customer' => ['customer_code' => 'CUS_mock_biz_01'],
                    'subscription_code' => 'SUB_mock_biz_01',
                    'email_token' => 'etok_mock_01',
                    'next_payment_date' => '2026-12-24T00:00:00Z',
                ],
            ], 200),
        ]);

        [$owner, $business] = $this->setupWorkspace('starter');
        Sanctum::actingAs($owner);

        $checkoutRes = $this->postJson('/api/billing/checkout', [
            'plan' => 'business',
            'callback_url' => 'https://app.tynbook.test/org/'.$business->uuid.'/billing',
        ])->assertStatus(201);

        $reference = $checkoutRes->json('reference');
        $checkoutRes->assertJsonPath('mode', 'paystack')
            ->assertJsonPath('authorization_url', 'https://checkout.paystack.com/mock_auth_123')
            ->assertJsonPath('subscription_payment.status', SubscriptionPayment::STATUS_PENDING);

        Http::assertSent(function (ClientRequest $request) use ($business) {
            return str_contains($request->url(), '/transaction/initialize')
                && ($request->data()['plan'] ?? null) === 'PLN_business_mock'
                && ($request->data()['amount'] ?? null) === 1_500_000
                && str_ends_with((string) ($request->data()['callback_url'] ?? ''), '/org/'.$business->uuid.'/billing')
                && ($request->data()['metadata']['purpose'] ?? null) === 'saas_subscription'
                && ($request->data()['metadata']['business_id'] ?? null) === $business->id;
        });

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'subscription.checkout_initialized')
                ->exists()
        );

        $verifyRes = $this->postJson('/api/billing/verify', [
            'reference' => $reference,
        ])->assertOk();

        $verifyRes->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('business.plan', 'business')
            ->assertJsonPath('business.subscription_status', 'active')
            ->assertJsonPath('usage.plan.id', 'business');

        $fresh = $business->fresh();
        $this->assertNotNull($fresh->plan_started_at);
        $this->assertNotNull($fresh->plan_renews_at);
        $this->assertSame('CUS_mock_biz_01', $fresh->paystack_customer_code);
        $this->assertSame('SUB_mock_biz_01', $fresh->paystack_subscription_code);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'subscription.activated')
                ->exists()
        );
    }

    public function test_webhook_signature_security_and_charge_success_idempotency(): void
    {
        $secret = 'sk_test_mock';
        $this->configurePaystack($secret);
        [$owner, $business] = $this->setupWorkspace('starter');

        // Invalid signature returns 401 across SaaS webhook events
        $events = [
            [
                'event' => 'charge.success',
                'data' => [
                    'reference' => 'PSK-INVALID-1',
                    'amount' => 1_500_000,
                    'metadata' => [
                        'purpose' => 'saas_subscription',
                        'business_id' => $business->id,
                        'plan' => 'growth',
                    ],
                ],
            ],
            [
                'event' => 'subscription.create',
                'data' => [
                    'subscription_code' => 'SUB_1',
                    'customer' => ['customer_code' => 'CUS_1'],
                    'metadata' => ['business_id' => $business->id],
                ],
            ],
            [
                'event' => 'subscription.disable',
                'data' => [
                    'subscription_code' => 'SUB_1',
                    'metadata' => ['business_id' => $business->id],
                ],
            ],
            [
                'event' => 'invoice.payment_failed',
                'data' => [
                    'reference' => 'FAIL_1',
                    'metadata' => ['business_id' => $business->id],
                ],
            ],
        ];

        foreach ($events as $payload) {
            $raw = json_encode($payload, JSON_THROW_ON_ERROR);
            $this->call('POST', '/api/webhooks/paystack', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PAYSTACK_SIGNATURE' => 'tampered_signature_xyz',
            ], $raw)->assertStatus(401);
        }

        // Valid signed charge.success activates plan & creates SubscriptionPayment
        $chargePayload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK-GROWTH-VALID-01',
                'amount' => 1_500_000,
                'customer' => ['customer_code' => 'CUS_VALID_01'],
                'metadata' => [
                    'purpose' => 'saas_subscription',
                    'business_id' => $business->id,
                    'user_id' => $owner->id,
                    'plan' => 'growth',
                ],
            ],
        ];

        $this->signedWebhookCall($chargePayload, $secret)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $this->assertSame('business', $business->fresh()->plan);
        $this->assertSame(1, SubscriptionPayment::where('reference', 'PSK-GROWTH-VALID-01')->count());

        // Replaying the exact same charge.success is idempotent
        $this->signedWebhookCall($chargePayload, $secret)
            ->assertOk()
            ->assertJsonPath('status', 'already_processed');

        $this->assertSame(1, SubscriptionPayment::where('reference', 'PSK-GROWTH-VALID-01')->count());
    }

    public function test_subscription_create_payment_failed_grace_period_and_expired_grace_downgrade(): void
    {
        $secret = 'sk_test_mock';
        $this->configurePaystack($secret);
        [$owner, $business] = $this->setupWorkspace('growth', [
            'paystack_customer_code' => 'CUS_GRACE_01',
            'plan_started_at' => now()->subMonth(),
            'plan_renews_at' => now(),
        ]);
        Sanctum::actingAs($owner);

        // 1. subscription.create stores subscription_code and email_token
        $this->signedWebhookCall([
            'event' => 'subscription.create',
            'data' => [
                'subscription_code' => 'SUB_LIVE_998877',
                'email_token' => 'etok_secret_5544',
                'next_payment_date' => '2026-12-24T00:00:00Z',
                'customer' => ['customer_code' => 'CUS_GRACE_01'],
                'metadata' => ['business_id' => $business->id],
            ],
        ], $secret)->assertOk()->assertJsonPath('status', 'processed');

        $fresh = $business->fresh();
        $this->assertSame('SUB_LIVE_998877', $fresh->paystack_subscription_code);
        $this->assertSame('etok_secret_5544', $fresh->paystack_email_token);

        // 2. invoice.payment_failed increments failed_payment_attempts and enters grace_period
        $failRes = $this->signedWebhookCall([
            'event' => 'invoice.payment_failed',
            'data' => [
                'subscription' => ['subscription_code' => 'SUB_LIVE_998877'],
                'customer' => ['customer_code' => 'CUS_GRACE_01'],
                'invoice_code' => 'INV_RENEW_FAIL_01',
                'transaction' => [
                    'reference' => 'PSK-FAIL-01',
                    'gateway_response' => 'Insufficient funds',
                ],
            ],
        ], $secret)->assertOk();

        $failRes->assertJsonPath('status', 'processed')
            ->assertJsonPath('subscription_status', 'grace_period');

        $fresh = $business->fresh();
        $this->assertSame(1, $fresh->failed_payment_attempts);
        $this->assertSame('grace_period', $fresh->subscription_status);
        $this->assertNotNull($fresh->grace_ends_at);
        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'subscription.payment_failed')
                ->exists()
        );

        // During active grace period, effective entitlements remain Business
        $entitlements = app(EntitlementService::class);
        $this->assertSame('business', $entitlements->resolveEffectivePlanId($fresh));
        $this->assertTrue($entitlements->canUseRecurringInvoices($fresh));
        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('usage.in_grace_period', true)
            ->assertJsonPath('usage.plan.id', 'business');

        // 3. Once grace_ends_at expires, effective entitlements downgrade to starter
        $fresh->update(['grace_ends_at' => now()->subMinute()]);
        $owner->fresh()->update(['grace_ends_at' => now()->subMinute()]);
        $expired = $fresh->fresh();

        $this->assertSame('starter', $entitlements->resolveEffectivePlanId($expired));
        $this->assertFalse($entitlements->canUseRecurringInvoices($expired));
        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('usage.in_grace_period', false)
            ->assertJsonPath('usage.plan.id', 'starter');
        $this->getJson('/api/recurring-invoices')->assertStatus(402);

        // A subsequent failed renewal after grace expiry persists plan downgrade to starter
        $this->signedWebhookCall([
            'event' => 'invoice.payment_failed',
            'data' => [
                'subscription_code' => 'SUB_LIVE_998877',
                'customer' => ['customer_code' => 'CUS_GRACE_01'],
                'invoice_code' => 'INV_RENEW_FAIL_02',
                'transaction' => [
                    'reference' => 'PSK-FAIL-02',
                    'gateway_response' => 'Declined',
                ],
            ],
        ], $secret)->assertOk();

        $downgraded = $business->fresh();
        $this->assertSame('starter', $downgraded->plan);
        $this->assertSame('active', $downgraded->subscription_status);
        $this->assertNull($downgraded->grace_ends_at);
        $this->assertSame(2, $downgraded->failed_payment_attempts);
    }

    public function test_subscription_disable_webhook_cancel_and_downgrade_lifecycle(): void
    {
        $secret = 'sk_test_mock';
        $this->configurePaystack($secret);

        Http::fake([
            'https://api.paystack.co/subscription/disable' => Http::response([
                'status' => true,
                'message' => 'Subscription disabled successfully',
            ], 200),
        ]);

        [$owner, $business] = $this->setupWorkspace('enterprise', [
            'paystack_customer_code' => 'CUS_LIFE_01',
            'paystack_subscription_code' => 'SUB_LIFE_01',
            'paystack_email_token' => 'etok_life_01',
            'plan_started_at' => now()->subDays(10),
            'plan_renews_at' => now()->addDays(20),
        ]);
        $owner->update([
            'paystack_customer_code' => 'CUS_LIFE_01',
            'paystack_subscription_code' => 'SUB_LIFE_01',
            'paystack_email_token' => 'etok_life_01',
            'plan_renews_at' => $business->plan_renews_at,
        ]);
        Sanctum::actingAs($owner);

        // 1. Scheduled downgrade from Enterprise -> Business calls Paystack disable & schedules pending_downgrade_plan
        $downRes = $this->postJson('/api/billing/downgrade', [
            'plan' => 'business',
            'immediate' => false,
            'reason' => 'Right-sizing seats',
        ])->assertOk();

        $downRes->assertJsonPath('status', 'downgrade_scheduled')
            ->assertJsonPath('business.pending_downgrade_plan', 'business');

        Http::assertSent(function (ClientRequest $request) {
            return str_contains($request->url(), '/subscription/disable')
                && ($request->data()['code'] ?? null) === 'SUB_LIFE_01'
                && ($request->data()['token'] ?? null) === 'etok_life_01';
        });

        // 2. Cancel at period end marks cancelled_at & subscription_status=cancelled while preserving access until renewal date
        $cancelRes = $this->postJson('/api/billing/cancel', [
            'immediate' => false,
            'reason' => 'End of project',
        ])->assertOk();

        $cancelRes->assertJsonPath('status', 'cancelled_at_period_end')
            ->assertJsonPath('business.subscription_status', 'cancelled');

        $fresh = $business->fresh();
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame('enterprise', app(EntitlementService::class)->resolveEffectivePlanId($fresh));

        // Once plan_renews_at passes after cancel, effective plan falls back to starter
        $fresh->update(['plan_renews_at' => now()->subMinute()]);
        $owner->fresh()->update(['plan_renews_at' => now()->subMinute()]);
        $this->assertSame('starter', app(EntitlementService::class)->resolveEffectivePlanId($fresh->fresh()));

        // 3. Immediate cancel moves plan directly to starter
        $fresh->update([
            'plan' => 'business',
            'subscription_status' => 'active',
            'cancelled_at' => null,
            'pending_downgrade_plan' => null,
            'plan_renews_at' => now()->addDays(15),
        ]);
        $owner->fresh()->update([
            'plan' => 'business',
            'subscription_status' => 'active',
            'cancelled_at' => null,
            'pending_downgrade_plan' => null,
            'plan_renews_at' => now()->addDays(15),
        ]);

        $this->postJson('/api/billing/cancel', ['immediate' => true])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled_immediately')
            ->assertJsonPath('business.plan', 'starter')
            ->assertJsonPath('business.subscription_status', 'active')
            ->assertJsonPath('business.plan_renews_at', null);

        // 4. subscription.disable webhook marks an active subscription cancelled
        [$otherOwner, $otherBiz] = $this->setupWorkspace('growth', [
            'paystack_subscription_code' => 'SUB_WEBHOOK_DISABLE',
            'plan_renews_at' => now()->addDays(12),
        ]);

        $this->signedWebhookCall([
            'event' => 'subscription.disable',
            'data' => [
                'subscription_code' => 'SUB_WEBHOOK_DISABLE',
            ],
        ], $secret)->assertOk()->assertJsonPath('status', 'processed');

        $otherFresh = $otherBiz->fresh();
        $this->assertSame('cancelled', $otherFresh->subscription_status);
        $this->assertSame('starter', $otherFresh->pending_downgrade_plan);
        $this->assertNotNull($otherFresh->cancelled_at);

        $this->assertTrue(
            AuditLog::where('business_id', $otherBiz->id)
                ->where('action', 'subscription.cancelled')
                ->exists()
        );
    }

    public function test_annual_billing_cycle_charges_annual_price_and_sets_one_year_renewal(): void
    {
        $this->configurePaystack('sk_test_mock');

        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/mock_annual_123',
                    'access_code' => 'acc_annual_123',
                    'reference' => 'CNG-SUB-IGNORED',
                ],
            ], 200),
            'https://api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'amount' => 15_000_000,
                    'customer' => ['customer_code' => 'CUS_annual_01'],
                    'subscription_code' => 'SUB_annual_01',
                    'email_token' => 'etok_annual_01',
                ],
            ], 200),
        ]);

        [$owner, $business] = $this->setupWorkspace('starter');
        Sanctum::actingAs($owner);

        $checkoutRes = $this->postJson('/api/billing/checkout', [
            'plan' => 'business',
            'billing_cycle' => 'annual',
        ])->assertCreated()
            ->assertJsonPath('mode', 'paystack');

        $reference = $checkoutRes->json('reference');

        $verifyRes = $this->postJson('/api/billing/verify', [
            'reference' => $reference,
        ])->assertOk();

        $verifyRes->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('business.plan', 'business');

        $payment = SubscriptionPayment::where('reference', $reference)->firstOrFail();
        $this->assertSame('annual', $payment->billing_period);
        $this->assertSame(15_000_000, $payment->amount_kobo);

        $renewsAt = $business->fresh()->plan_renews_at;
        $this->assertNotNull($renewsAt);
        $this->assertTrue($renewsAt->gt(now()->addMonths(11)));
    }

    public function test_billing_overview_auto_reconciles_recent_pending_checkout_payment(): void
    {
        $this->configurePaystack('sk_test_mock');

        Http::fake([
            'https://api.paystack.co/transaction/verify/CNG-SUB-RECON-01' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'amount' => 1_500_000,
                    'currency' => 'NGN',
                    'customer' => ['customer_code' => 'CUS_recon_01'],
                    'subscription_code' => 'SUB_recon_01',
                    'email_token' => 'etok_recon_01',
                ],
            ], 200),
        ]);

        [$owner, $business] = $this->setupWorkspace('starter');
        Sanctum::actingAs($owner);

        $payment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'plan' => 'business',
            'billing_period' => 'monthly',
            'amount_kobo' => 1_500_000,
            'reference' => 'CNG-SUB-RECON-01',
            'provider' => 'paystack',
            'authorization_url' => 'https://checkout.paystack.com/recon_01',
            'status' => SubscriptionPayment::STATUS_PENDING,
        ]);

        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('usage.plan.id', 'business')
            ->assertJsonPath('subscription_payments.0.status', 'confirmed');

        $this->assertSame('business', $business->fresh()->plan);
        $this->assertSame(SubscriptionPayment::STATUS_CONFIRMED, $payment->fresh()->status);
    }
}
