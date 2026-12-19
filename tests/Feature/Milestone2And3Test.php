<?php

namespace Tests\Feature;

use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Milestone2And3Test extends TestCase
{
    use RefreshDatabase;

    private function createBusinessWithCustomer(array $businessAttrs = [], array $customerAttrs = []): array
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Kano Distributors Ltd',
            'plan' => 'starter',
            ...$businessAttrs,
        ]);
        $business->users()->attach($user->id, ['role' => 'owner']);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Chidi Okafor',
            'email' => 'chidi@buyer.ng',
            'phone' => '08031234567',
            ...$customerAttrs,
        ]);

        return [$user, $business, $customer];
    }

    public function test_automated_chasers_queue_notification_jobs(): void
    {
        Queue::fake();

        [$user, $business, $customer] = $this->createBusinessWithCustomer([
            'plan' => 'business',
            'plan_renews_at' => now()->addMonth(),
        ]);
        $user->forceFill(['plan' => 'business', 'plan_renews_at' => now()->addMonth()])->save();

        ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Due Reminder',
            'trigger_days_offset' => 0,
            'channel' => 'whatsapp',
            'template_body' => 'Pay {{invoice_number}} ({{amount_due}}) at {{payment_link}}',
            'is_active' => true,
        ]);

        Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-Q-001',
            'public_token' => 'tok_q_001',
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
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

        $count = app(ChaserService::class)->runAutomatedChasers($business);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'status' => ChaserLog::STATUS_QUEUED,
        ]);
        Queue::assertPushed(SendChaserNotificationJob::class, 1);
    }

    public function test_whatsapp_termii_and_email_adapters_deliver_and_record_provider_ids(): void
    {
        config([
            'services.whatsapp.token' => 'wa_test_token',
            'services.whatsapp.phone_number_id' => '99887766',
            'services.termii.api_key' => 'termii_test_key',
            'services.termii.sender_id' => 'TynBook',
            'mail.default' => 'smtp',
        ]);

        Mail::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.HBgLMjM0ODAzMTIzNDU2Nw']],
            ], 200),
            'api.ng.termii.com/*' => Http::response([
                'message_id' => 'termii-msg-8821',
                'message' => 'Successfully Sent',
            ], 200),
        ]);

        [$user, $business, $customer] = $this->createBusinessWithCustomer([
            'plan' => 'business',
            'plan_renews_at' => now()->addMonth(),
        ]);
        $user->forceFill(['plan' => 'business', 'plan_renews_at' => now()->addMonth()])->save();

        foreach (['whatsapp', 'sms', 'email'] as $idx => $channel) {
            ChaserRule::create([
                'business_id' => $business->id,
                'name' => "Rule {$channel}",
                'trigger_days_offset' => 0,
                'channel' => $channel,
                'template_body' => "Reminder {$idx} for {{invoice_number}} via {{payment_link}}",
                'is_active' => true,
            ]);
        }

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-MULTI-001',
            'public_token' => 'tok_multi_001',
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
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

        $count = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(3, $count);

        $this->assertDatabaseHas('chaser_logs', [
            'invoice_id' => $invoice->id,
            'channel' => 'whatsapp',
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'whatsapp_cloud',
            'provider_message_id' => 'wamid.HBgLMjM0ODAzMTIzNDU2Nw',
        ]);

        $this->assertDatabaseHas('chaser_logs', [
            'invoice_id' => $invoice->id,
            'channel' => 'sms',
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'termii',
            'provider_message_id' => 'termii-msg-8821',
        ]);

        $this->assertDatabaseHas('chaser_logs', [
            'invoice_id' => $invoice->id,
            'channel' => 'email',
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'laravel_mail:smtp',
        ]);

        Mail::assertSent(InvoiceChaserMail::class, 1);

        Http::assertSent(fn ($req) => str_contains($req->url(), 'graph.facebook.com')
            && $req['to'] === '2348031234567');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.ng.termii.com')
            && $req['to'] === '2348031234567');
    }

    public function test_email_chaser_marks_failed_when_customer_email_is_missing(): void
    {
        [, $business, $customer] = $this->createBusinessWithCustomer([], ['email' => null]);

        ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Email Overdue',
            'trigger_days_offset' => 0,
            'channel' => 'email',
            'template_body' => 'Pay {{invoice_number}}',
            'is_active' => true,
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-NOEMAIL-1',
            'public_token' => 'tok_noemail_1',
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
            'subtotal_kobo' => 250_000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 250_000,
            'net_payable_kobo' => 250_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        $dispatched = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(0, $dispatched);
        $this->assertDatabaseCount('chaser_logs', 0);

        // Direct adapter dispatch with empty email returns failed with clear error message
        $result = app(\Modules\Notifications\Services\EmailChaserAdapter::class)->send(
            $invoice,
            '',
            'Pay INV-NOEMAIL-1',
            'http://localhost:5173/i/tok_noemail_1'
        );
        $this->assertFalse($result->success);
        $this->assertSame(ChaserLog::STATUS_FAILED, $result->status);
        $this->assertSame('Customer email address is missing or invalid.', $result->errorMessage);
    }

    public function test_paystack_saas_checkout_verify_and_webhook_upgrade_plan_idempotently(): void
    {
        config([
            'services.payment_provider' => 'paystack',
            'services.paystack.secret_key' => 'sk_test_platform_tynbook',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.growth_plan_code' => 'PLN_growth_123',
        ]);

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/xyz123',
                    'access_code' => 'acc_xyz123',
                    'reference' => 'CNG-SUB-MOCK',
                ],
            ], 200),
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'amount' => 1_500_000,
                    'customer' => ['customer_code' => 'CUS_tynbook_01'],
                    'subscription_code' => 'SUB_tynbook_01',
                ],
            ], 200),
        ]);

        [$user, $business] = $this->createBusinessWithCustomer();
        Sanctum::actingAs($user);

        // 1. Initialize checkout
        $checkoutRes = $this->postJson('/api/billing/checkout', ['plan' => 'growth']);
        $checkoutRes->assertCreated()
            ->assertJsonPath('mode', 'paystack')
            ->assertJsonPath('authorization_url', 'https://checkout.paystack.com/xyz123');

        $reference = $checkoutRes->json('reference');
        $this->assertSame('starter', $business->fresh()->plan);

        // 2. Verify callback upgrades business to business (canonical plan for growth alias)
        $verifyRes = $this->postJson('/api/billing/verify', ['reference' => $reference]);
        $verifyRes->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('business.plan', 'business');

        $this->assertSame('CUS_tynbook_01', $business->fresh()->paystack_customer_code);

        // 3. Repeat verify is idempotent
        $this->postJson('/api/billing/verify', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('status', 'already_processed');

        // 4. Tenant isolation on verify: another user cannot verify this reference
        [$otherUser] = $this->createBusinessWithCustomer();
        Sanctum::actingAs($otherUser);
        $this->postJson('/api/billing/verify', ['reference' => $reference])->assertNotFound();

        // 5. SaaS subscription webhook upgrades business to Business plan
        $webhookPayload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK_SUB_WEBHOOK_999',
                'amount' => 4_500_000,
                'customer' => ['customer_code' => 'CUS_tynbook_01'],
                'metadata' => [
                    'purpose' => 'saas_subscription',
                    'business_id' => $business->id,
                    'plan' => 'business',
                ],
            ],
        ]);
        $sig = hash_hmac('sha512', $webhookPayload, 'sk_test_platform_tynbook');

        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $webhookPayload)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame('business', $business->fresh()->plan);
        $this->assertDatabaseHas('subscription_payments', [
            'business_id' => $business->id,
            'reference' => 'PSK_SUB_WEBHOOK_999',
            'status' => SubscriptionPayment::STATUS_CONFIRMED,
        ]);

        // Duplicate webhook is idempotent
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $webhookPayload)->assertOk()->assertJson(['status' => 'already_processed']);
    }

    public function test_invoices_customers_and_payments_are_paginated(): void
    {
        [$user, $business] = $this->createBusinessWithCustomer();
        Sanctum::actingAs($user);

        // Create 4 more customers (5 total) and 5 invoices + 5 confirmed payments
        $customers = [];
        for ($i = 1; $i <= 5; $i++) {
            $c = Customer::create([
                'business_id' => $business->id,
                'name' => sprintf('Client %02d', $i),
                'phone' => '0803000000'.$i,
            ]);
            $customers[] = $c;

            $inv = Invoice::create([
                'business_id' => $business->id,
                'customer_id' => $c->id,
                'invoice_number' => sprintf('INV-PG-%03d', $i),
                'public_token' => "tok_pg_{$i}",
                'issue_date' => now()->subDays($i)->toDateString(),
                'due_date' => now()->addDays(10)->toDateString(),
                'subtotal_kobo' => 100_000,
                'vat_rate' => 0,
                'vat_kobo' => 0,
                'wht_rate' => 0,
                'wht_kobo' => 0,
                'total_kobo' => 100_000,
                'net_payable_kobo' => 100_000,
                'paid_kobo' => 100_000,
                'status' => Invoice::STATUS_PAID,
            ]);

            Payment::create([
                'business_id' => $business->id,
                'invoice_id' => $inv->id,
                'customer_id' => $c->id,
                'amount_kobo' => 100_000,
                'method' => 'bank_transfer',
                'status' => Payment::STATUS_CONFIRMED,
                'reference' => "REF-{$i}",
                'paid_at' => now()->subHours($i),
            ]);
        }

        // Invoices pagination (5 total -> page 2 of per_page=2 has 2 items)
        $invPage2 = $this->getJson('/api/invoices?per_page=2&page=2');
        $invPage2->assertOk()
            ->assertJsonCount(2, 'invoices')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.from', 3)
            ->assertJsonPath('meta.to', 4);

        // Customers pagination (6 total -> page 3 of per_page=2 has 2 items)
        $custPage3 = $this->getJson('/api/customers?per_page=2&page=3');
        $custPage3->assertOk()
            ->assertJsonCount(2, 'customers')
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.total', 6);

        // Payments pagination (5 total -> page 2 of per_page=3 has 2 items)
        $payPage2 = $this->getJson('/api/payments?per_page=3&page=2&status=confirmed');
        $payPage2->assertOk()
            ->assertJsonCount(2, 'payments')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 5);
    }
}
