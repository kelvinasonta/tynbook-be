<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Tests\TestCase;

class TenantGatewayAndMatcherTest extends TestCase
{
    use RefreshDatabase;

    private function registerBusiness(string $email, string $bizName): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Sadiq Umar',
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->forceFill(['email_verified_at' => now()])->save();
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        Sanctum::actingAs($user);

        return [$user, $business];
    }

    public function test_business_can_configure_byo_paystack_and_bachs_and_accept_public_invoice_checkout(): void
    {
        Http::fake([
            'sandbox-api.bachs.io/v1/checkout-sessions' => Http::response([
                'data' => [
                    'id' => 'cs_tenant_bachs_1',
                    'checkout_url' => 'https://checkout.bachs.io/s/cs_tenant_bachs_1',
                ],
            ], 200),
        ]);

        [, $business] = $this->registerBusiness('byo-gw@collect.ng', 'Umar Logistics Ltd');

        // Save BYO Paystack + Bachs credentials and set preferred gateway to Bachs
        $this->putJson("/api/organizations/{$business->uuid}", [
            'name' => 'Umar Logistics Ltd',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
            'preferred_payment_gateway' => 'bachs',
            'paystack_public_key' => 'pk_test_tenant_123',
            'paystack_secret_key' => 'sk_test_tenant_456',
            'bachs_secret_key' => 'sk_sandbox_tenant_789',
            'bachs_webhook_secret' => 'whsec_tenant_bachs_000',
        ])->assertOk()
            ->assertJsonPath('business.preferred_payment_gateway', 'bachs')
            ->assertJsonPath('business.has_paystack_credentials', true)
            ->assertJsonPath('business.has_bachs_credentials', true);

        $cust = $this->postJson('/api/customers', [
            'name' => 'Kano Mills',
            'email' => 'ap@kanomills.ng',
            'phone' => '08031112233',
        ])->assertCreated();

        $inv = $this->postJson('/api/invoices', [
            'customer_id' => $cust->json('customer.id'),
            'document_type' => 'invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [
                ['description' => 'Haulage', 'quantity' => 1, 'unit_price_kobo' => 5000000, 'tax_treatment' => 'taxable'],
            ],
        ])->assertCreated();

        $publicToken = $inv->json('invoice.public_token');
        $invNumber = $inv->json('invoice.invoice_number');
        $netKobo = (int) $inv->json('invoice.net_payable_kobo');

        // Public portal shows online_payment enabled with Bachs
        $this->getJson("/api/public/invoices/{$publicToken}")
            ->assertOk()
            ->assertJsonPath('online_payment.enabled', true)
            ->assertJsonPath('online_payment.provider', 'bachs');

        // Client initializes checkout using business's own Bachs key
        $checkout = $this->postJson("/api/public/invoices/{$publicToken}/checkout", [])
            ->assertCreated()
            ->assertJsonPath('provider', 'bachs')
            ->assertJsonPath('authorization_url', 'https://checkout.bachs.io/s/cs_tenant_bachs_1');

        $ref = $checkout->json('reference');

        // Tenant Bachs webhook signed with business's own whsec_tenant_bachs_000 marks invoice paid
        $webhookPayload = json_encode([
            'event' => 'collection.succeeded',
            'data' => [
                'reference' => $ref,
                'amount' => $netKobo,
                'currency' => 'NGN',
                'metadata' => [
                    'invoice_token' => $publicToken,
                    'invoice_number' => $invNumber,
                    'business_id' => $business->id,
                ],
            ],
        ]);
        $sig = hash_hmac('sha256', (string) $webhookPayload, 'whsec_tenant_bachs_000');

        $this->call('POST', '/api/webhooks/bachs', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BACHS_SIGNATURE' => $sig,
        ], $webhookPayload)->assertOk()->assertJsonPath('scope', 'invoice');

        $this->getJson('/api/invoices/'.$inv->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.status', 'paid');
    }

    public function test_account_number_auto_matcher_matches_and_reconciles_without_bank_api(): void
    {
        $this->registerBusiness('matcher@collect.ng', 'Matcher Supply Co');

        $cust = $this->postJson('/api/customers', [
            'name' => 'Ikeja Hardware',
            'email' => 'finance@ikejahw.ng',
            'phone' => '08090001122',
            'bank_account_number' => '0123456789',
            'bank_name' => 'GTBank',
        ])->assertCreated();

        $inv = $this->postJson('/api/invoices', [
            'customer_id' => $cust->json('customer.id'),
            'document_type' => 'invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'mark_sent' => true,
            'vat_rate' => 0,
            'items' => [
                ['description' => 'Steel Pipes', 'quantity' => 1, 'unit_price_kobo' => 15000000, 'tax_treatment' => 'exempt'],
            ],
        ])->assertCreated();

        $invId = $inv->json('invoice.id');
        $invNumber = $inv->json('invoice.invoice_number');

        // Parse credit alert containing sender account number & amount (no invoice number in text!)
        $parseRes = $this->postJson('/api/payments/auto-match/parse', [
            'alerts_text' => 'Credit Alert: ₦150,000.00 from 0123456789 IKEJA HARDWARE Ref: NIP-998877',
        ])->assertOk()
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('credits.0.sender_account_number', '0123456789')
            ->assertJsonPath('credits.0.match.invoice_number', $invNumber)
            ->assertJsonPath('credits.0.match.confidence', 'high');

        // Apply matched credit -> records payment & marks invoice paid
        $this->postJson('/api/payments/auto-match/apply', [
            'matches' => [
                [
                    'invoice_id' => $invId,
                    'amount_kobo' => 15000000,
                    'sender_account_number' => '0123456789',
                    'sender_name' => 'IKEJA HARDWARE',
                    'reference' => 'NIP-998877',
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('recorded_count', 1);

        $this->getJson("/api/invoices/{$invId}")
            ->assertOk()
            ->assertJsonPath('invoice.status', 'paid')
            ->assertJsonPath('invoice.balance_kobo', 0);
    }
}
