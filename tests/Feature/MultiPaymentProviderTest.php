<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Tests\TestCase;

class MultiPaymentProviderTest extends TestCase
{
    use RefreshDatabase;

    private function registerUser(string $email, string $bizName, bool $superAdmin = false): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Kelechi Eze',
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        if ($superAdmin) {
            $user->forceFill(['is_super_admin' => true])->save();
        }
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();

        return [$user, $business];
    }

    public function test_admin_can_switch_active_payment_provider_live_between_paystack_bachs_and_flutterwave(): void
    {
        config([
            'services.payment_provider' => 'paystack',
            'services.paystack.secret_key' => 'sk_test_ps',
            'services.bachs.secret_key' => 'sk_sandbox_bachs',
            'services.flutterwave.secret_key' => 'FLWSECK_TEST-flw',
        ]);

        [$admin] = $this->registerUser('admin-gw@tynbook.ng', 'Admin HQ', true);
        Sanctum::actingAs($admin);

        // Default is paystack
        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('active_payment_provider', 'paystack');

        // Switch live to Bachs
        $this->putJson('/api/admin/settings', [
            'active_payment_provider' => 'bachs',
        ])->assertOk()
            ->assertJsonPath('active_payment_provider', 'bachs');

        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('active_payment_provider', 'bachs');

        // Switch live to Flutterwave
        $this->putJson('/api/admin/settings', [
            'active_payment_provider' => 'flutterwave',
        ])->assertOk()
            ->assertJsonPath('active_payment_provider', 'flutterwave');

        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonPath('active_payment_provider', 'flutterwave');
    }

    public function test_bachs_checkout_verify_and_signed_webhook_activate_subscription(): void
    {
        config([
            'services.payment_provider' => 'bachs',
            'services.bachs.secret_key' => 'sk_sandbox_test_123',
            'services.bachs.webhook_secret' => 'whsec_test_bachs_999',
            'services.bachs.base_url' => '',
        ]);

        Http::fake([
            'sandbox-api.bachs.io/v1/checkout-sessions' => Http::response([
                'data' => [
                    'id' => 'cs_bachs_001',
                    'checkout_url' => 'https://checkout.bachs.io/s/cs_bachs_001',
                ],
            ], 200),
            'sandbox-api.bachs.io/v1/checkout-sessions/cs_bachs_001' => Http::response([
                'data' => [
                    'id' => 'cs_bachs_001',
                    'status' => 'succeeded',
                    'amount' => 1_500_000,
                    'currency' => 'NGN',
                ],
            ], 200),
        ]);

        [$user, $business] = $this->registerUser('bachs-user@tynbook.ng', 'Bachs Client Ltd');
        Sanctum::actingAs($user);

        $checkout = $this->postJson('/api/billing/checkout', ['plan' => 'business'])
            ->assertCreated()
            ->assertJsonPath('mode', 'bachs')
            ->assertJsonPath('provider', 'bachs')
            ->assertJsonPath('authorization_url', 'https://checkout.bachs.io/s/cs_bachs_001');

        $ref = $checkout->json('reference');

        // Verify callback activates business plan
        $this->postJson('/api/billing/verify', ['reference' => $ref])
            ->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('provider', 'bachs')
            ->assertJsonPath('business.plan', 'business');

        // Webhook signature check: invalid signature -> 401
        $this->postJson('/api/webhooks/bachs', ['event' => 'collection.succeeded'], [
            'X-Bachs-Signature' => 'bad_sig',
        ])->assertStatus(401);

        // Valid signed webhook for already-confirmed payment -> idempotent already_processed
        $webhookBody = json_encode([
            'event' => 'collection.succeeded',
            'data' => [
                'reference' => $ref,
                'amount' => 1_500_000,
            ],
        ]);
        $sig = hash_hmac('sha256', (string) $webhookBody, 'whsec_test_bachs_999');

        $this->call('POST', '/api/webhooks/bachs', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BACHS_SIGNATURE' => $sig,
        ], $webhookBody)->assertOk()->assertJsonPath('status', 'already_processed');

        $this->assertSame('business', $business->fresh()->plan);
    }

    public function test_flutterwave_checkout_verify_and_webhook_activate_subscription(): void
    {
        config([
            'services.payment_provider' => 'flutterwave',
            'services.flutterwave.secret_key' => 'FLWSECK_TEST-secret',
            'services.flutterwave.webhook_hash' => 'flw_hash_secret_123',
            'services.flutterwave.base_url' => 'https://api.flutterwave.com/v3',
        ]);

        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'message' => 'Hosted Link',
                'data' => [
                    'link' => 'https://checkout.flutterwave.com/v3/hosted/pay/flw_abc',
                ],
            ], 200),
            'api.flutterwave.com/v3/transactions/verify_by_reference*' => Http::response([
                'status' => 'success',
                'data' => [
                    'status' => 'successful',
                    'amount' => 15000, // ₦15,000 -> 1,500,000 kobo
                    'currency' => 'NGN',
                    'customer' => ['id' => 9912],
                ],
            ], 200),
        ]);

        [$user, $business] = $this->registerUser('flw-user@tynbook.ng', 'Flutterwave Client Ltd');
        Sanctum::actingAs($user);

        $checkout = $this->postJson('/api/billing/checkout', ['plan' => 'business'])
            ->assertCreated()
            ->assertJsonPath('mode', 'flutterwave')
            ->assertJsonPath('provider', 'flutterwave')
            ->assertJsonPath('authorization_url', 'https://checkout.flutterwave.com/v3/hosted/pay/flw_abc');

        $ref = $checkout->json('reference');

        // Invalid verif-hash -> 401
        $this->postJson('/api/webhooks/flutterwave', ['event' => 'charge.completed'], [
            'verif-hash' => 'wrong_hash',
        ])->assertStatus(401);

        // Valid signed Flutterwave webhook activates subscription
        $this->postJson('/api/webhooks/flutterwave', [
            'event' => 'charge.completed',
            'data' => [
                'tx_ref' => $ref,
                'status' => 'successful',
                'amount' => 15000,
                'currency' => 'NGN',
            ],
        ], [
            'verif-hash' => 'flw_hash_secret_123',
        ])->assertOk()->assertJsonPath('status', 'queued');

        $this->assertSame('business', $business->fresh()->plan);

        // Verify endpoint is now idempotent
        $this->postJson('/api/billing/verify', ['reference' => $ref])
            ->assertOk()
            ->assertJsonPath('status', 'already_processed');
    }

    public function test_flutterwave_webhook_rejects_tampered_amount_and_bachs_rejects_stale_timestamp(): void
    {
        config([
            'services.flutterwave.secret_key' => 'FLWSECK_TEST-secret',
            'services.flutterwave.webhook_hash' => 'flw_hash_secret_123',
            'services.flutterwave.base_url' => 'https://api.flutterwave.com/v3',
            'services.bachs.webhook_secret' => 'whsec_test_bachs_999',
        ]);

        // Flutterwave server-side verify says 100 NGN, webhook claims 15,000 NGN -> 422
        Http::fake([
            'api.flutterwave.com/v3/transactions/verify_by_reference*' => Http::response([
                'status' => 'success',
                'data' => [
                    'status' => 'successful',
                    'amount' => 100,
                    'currency' => 'NGN',
                ],
            ], 200),
        ]);

        $this->postJson('/api/webhooks/flutterwave', [
            'event' => 'charge.completed',
            'data' => [
                'tx_ref' => 'SUB-TAMPERED-001',
                'status' => 'successful',
                'amount' => 15000,
                'currency' => 'NGN',
            ],
        ], [
            'verif-hash' => 'flw_hash_secret_123',
        ])->assertOk()->assertJsonPath('status', 'queued');

        $this->assertDatabaseMissing('payments', ['reference' => 'SUB-TAMPERED-001']);

        // Stale Bachs t=...,v1=... signature (> 300s old) -> 401
        $body = json_encode([
            'event' => 'collection.succeeded',
            'data' => ['reference' => 'BACHS-STALE-001', 'amount' => 10000],
        ]);
        $staleTs = (string) (time() - 600);
        $staleSig = hash_hmac('sha256', "{$staleTs}.{$body}", 'whsec_test_bachs_999');

        $this->call('POST', '/api/webhooks/bachs', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BACHS_SIGNATURE' => "t={$staleTs},v1={$staleSig}",
        ], (string) $body)->assertStatus(401);
    }

    public function test_subscribe_endpoint_cannot_bypass_paid_checkout_when_bachs_is_configured(): void
    {
        config([
            'services.payment_provider' => 'bachs',
            'services.paystack.secret_key' => '',
            'services.bachs.secret_key' => 'sk_sandbox_bachs_bypass_guard',
        ]);

        [$user] = $this->registerUser('bypass-guard@tynbook.ng', 'Bypass Guard Ltd');
        Sanctum::actingAs($user);

        $this->postJson('/api/billing/subscribe', ['plan' => 'enterprise'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Use Bachs checkout to activate paid plans.');
    }
}
