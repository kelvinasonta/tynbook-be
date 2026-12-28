<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Jobs\EvaluateChaserWaterfallJob;
use Modules\Invoicing\Jobs\SendOwnerDailyBriefJob;
use Modules\Invoicing\Models\CustomerPaymentProfile;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\ChaserService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Invoicing\Services\OwnerDailyBriefService;
use Modules\Invoicing\Services\PayerBehaviorScoringService;
use Modules\Notifications\Actions\TriggerChaserWaterfallFallbackAction;
use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Notifications\Models\WhatsAppOutboundDispatch;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class WhatsAppPhase4AdaptiveIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private function seedPlatformMessaging(string $appSecret = 'plat-sec-4'): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'whatsapp_default'],
            [
                'value' => [
                    'enabled' => true,
                    'phone_number_id' => '100200300999',
                    'access_token' => Crypt::encryptString('plat-token-4'),
                    'app_secret' => Crypt::encryptString($appSecret),
                    'verify_token' => Crypt::encryptString('plat-verify-4'),
                    'api_version' => 'v21.0',
                ],
            ]
        );
        PlatformSetting::updateOrCreate(
            ['key' => 'termii_default'],
            [
                'value' => [
                    'enabled' => true,
                    'sender_id' => 'TynBook',
                    'channel' => 'generic',
                    'api_key' => Crypt::encryptString('termii-secret-4'),
                ],
            ]
        );
        app(WhatsAppCredentialResolver::class)->forgetCache();
    }

    private function createWorkspace(array $bizOverrides = [], array $ownerOverrides = []): array
    {
        $owner = User::factory()->create([
            'email_verified_at' => now(),
            ...$ownerOverrides,
        ]);

        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Ibadan Foods Group',
            'email' => 'ar@ibadanfoods.ng',
            'phone' => '+2348039001000',
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
            'plan' => 'growth',
            'whatsapp_mode' => 'platform_default',
            ...$bizOverrides,
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $ownerRole = $roles->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update([
            'active_business_id' => $business->id,
            'plan' => $business->plan,
        ]);

        return [$owner->fresh(), $business];
    }

    private function dispatchWebhook(array $payload, string $secret = 'plat-sec-4'): void
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $secret);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $raw)->assertOk();
    }

    public function test_meta_failed_webhook_and_timeout_waterfall_trigger_termii_sms_fallback_idempotently(): void
    {
        $this->seedPlatformMessaging();
        [, $business] = $this->createWorkspace();
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Abuja Hardware',
            'email' => 'pay@abujahardware.ng',
            'phone' => '+2348031230001',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Valves', 'quantity' => 1, 'unit_price_kobo' => 90_000_00]],
        ], $business->owner);
        $invoice->update(['status' => Invoice::STATUS_OVERDUE]);

        $rule = ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'WhatsApp + SMS Fallback',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 1,
            'channel' => 'whatsapp',
            'template_body' => 'Hello {{customer_name}}, settle {{invoice_number}} ({{amount_due}}).',
            'fallback_enabled' => true,
            'fallback_after_hours' => 4,
            'fallback_channel' => 'sms',
            'bundle_overdue_statements' => false,
            'use_adaptive_timing' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.WF_1']]], 200),
            'https://api.ng.termii.com/*' => Http::response(['message_id' => 'termii-msg-1', 'message' => 'Successfully Sent'], 200),
        ]);

        config()->set('queue.default', 'sync');

        $parent = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'chaser_rule_id' => $rule->id,
            'channel' => 'whatsapp',
            'event_type' => 'overdue_notice',
            'idempotency_key' => 'parent-wf-1',
            'recipient' => '2348031230001',
            'message_preview' => 'Reminder for '.$invoice->invoice_number,
            'status' => ChaserLog::STATUS_SENT,
            'delivery_status' => 'sent',
            'wamid' => 'wamid.WF_1',
            'provider_message_id' => 'wamid.WF_1',
            'sent_at' => now()->subMinutes(10),
        ]);

        WhatsAppOutboundDispatch::create([
            'wamid' => 'wamid.WF_1',
            'business_id' => $business->id,
            'phone_number_id' => '100200300999',
            'recipient_phone' => '+2348031230001',
            'dispatch_type' => 'chaser',
            'chaser_log_id' => $parent->id,
            'meta_status' => 'sent',
        ]);

        // 1. Meta sends failed webhook (131026 not on WhatsApp) -> immediate SMS fallback
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300999'],
                        'statuses' => [[
                            'id' => 'wamid.WF_1',
                            'status' => 'failed',
                            'timestamp' => '1760000500',
                            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->assertSame('fallback_triggered', $parent->fresh()->delivery_status);
        $this->assertDatabaseHas('chaser_logs', [
            'fallback_parent_log_id' => $parent->id,
            'channel' => 'sms',
            'status' => ChaserLog::STATUS_SENT,
        ]);

        // 2. Timeout job skips delivered logs & falls back undelivered logs past fallback_after_hours
        $staleLog = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'chaser_rule_id' => $rule->id,
            'channel' => 'whatsapp',
            'event_type' => 'overdue_notice',
            'idempotency_key' => 'parent-wf-timeout',
            'recipient' => '2348031230001',
            'message_preview' => 'Timeout check message',
            'status' => ChaserLog::STATUS_SENT,
            'delivery_status' => 'sent',
            'wamid' => 'wamid.WF_TIMEOUT',
            'sent_at' => now()->subHours(5),
        ]);

        $deliveredLog = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'chaser_rule_id' => $rule->id,
            'channel' => 'whatsapp',
            'event_type' => 'overdue_notice',
            'idempotency_key' => 'parent-wf-delivered',
            'recipient' => '2348031230001',
            'message_preview' => 'Already delivered',
            'status' => ChaserLog::STATUS_SENT,
            'delivery_status' => 'delivered',
            'delivered_at' => now()->subHours(4),
            'sent_at' => now()->subHours(6),
        ]);

        $triggered = (new EvaluateChaserWaterfallJob($business->id))->handle(app(TriggerChaserWaterfallFallbackAction::class));
        $this->assertSame(1, $triggered);
        $this->assertSame('fallback_triggered', $staleLog->fresh()->delivery_status);
        $this->assertSame('delivered', $deliveredLog->fresh()->delivery_status);

        // Re-running timeout job produces 0 duplicates
        $this->assertSame(0, (new EvaluateChaserWaterfallJob($business->id))->handle(app(TriggerChaserWaterfallFallbackAction::class)));
    }

    public function test_consolidated_overdue_statement_bundling_sends_single_digest(): void
    {
        Queue::fake();
        $this->seedPlatformMessaging();
        [$owner, $business] = $this->createWorkspace();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Multi-Invoice Corp',
            'email' => 'ap@multiinvoice.ng',
            'phone' => '+2348035550009',
        ]);

        foreach ([100_000_00, 200_000_00, 300_000_00] as $i => $amount) {
            $inv = app(InvoiceService::class)->create($business, $customer, [
                'issue_date' => now()->subDays(15)->toDateString(),
                'due_date' => now()->subDays(4 + $i)->toDateString(),
                'mark_sent' => true,
                'items' => [['description' => "Batch Supply #{$i}", 'quantity' => 1, 'unit_price_kobo' => $amount]],
            ], $owner);
            $inv->update(['status' => Invoice::STATUS_OVERDUE]);
        }

        $rule = ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Bundled Overdue WhatsApp',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 1,
            'channel' => 'whatsapp',
            'template_body' => 'Hello {{customer_name}}, {{invoice_number}} is due.',
            'bundle_overdue_statements' => true,
            'use_adaptive_timing' => false,
            'is_active' => true,
        ]);

        $count = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(1, $count);
        Queue::assertPushed(SendChaserNotificationJob::class, 1);

        $bundle = ChaserLog::where('business_id', $business->id)->firstOrFail();
        $this->assertTrue($bundle->is_consolidated_bundle);
        $this->assertCount(3, $bundle->bundle_invoice_ids);
        $this->assertStringContainsString('3 invoices', $bundle->message_preview);

        // Second run must skip all 3 bundled invoices cleanly
        $this->assertSame(0, app(ChaserService::class)->runAutomatedChasers($business));
    }

    public function test_behavioral_payer_scoring_adaptive_scheduling_and_api_endpoint(): void
    {
        Queue::fake();
        $this->seedPlatformMessaging();
        [$owner, $business] = $this->createWorkspace();

        $promptCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Prompt Pay Ltd',
            'email' => 'ap@promptpay.ng',
            'phone' => '+2348031110001',
        ]);
        $slowCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Slow Pay Ltd',
            'email' => 'ap@slowpay.ng',
            'phone' => '+2348031110002',
        ]);

        // Settle prompt invoice same day via 2pm payment + WhatsApp read history
        $inv1 = app(InvoiceService::class)->create($business, $promptCustomer, [
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Service A', 'quantity' => 1, 'unit_price_kobo' => 50_000_00]],
        ], $owner);

        $paidAt1400 = now($business->timezone ?: 'Africa/Lagos')->setTime(14, 15)->utc();
        Payment::create([
            'business_id' => $business->id,
            'invoice_id' => $inv1->id,
            'customer_id' => $promptCustomer->id,
            'amount_kobo' => 50_000_00,
            'method' => 'bank_transfer',
            'status' => Payment::STATUS_CONFIRMED,
            'paid_at' => $paidAt1400,
        ]);
        $inv1->update(['status' => Invoice::STATUS_PAID, 'paid_kobo' => 50_000_00, 'paid_at' => $paidAt1400]);

        ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $inv1->id,
            'customer_id' => $promptCustomer->id,
            'channel' => 'email',
            'event_type' => 'payment_reminder',
            'idempotency_key' => 'score-email-1',
            'recipient' => 'ap@promptpay.ng',
            'message_preview' => 'Email reminder',
            'status' => ChaserLog::STATUS_SENT,
            'delivery_status' => 'sent',
            'sent_at' => $paidAt1400->copy()->subHours(2),
        ]);

        // Slow customer paid 20 days late & broke 2 promises -> high_risk
        $inv2 = app(InvoiceService::class)->create($business, $slowCustomer, [
            'issue_date' => now()->subDays(30)->toDateString(),
            'due_date' => now()->subDays(20)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Service B', 'quantity' => 1, 'unit_price_kobo' => 80_000_00]],
        ], $owner);
        $inv2->update([
            'status' => Invoice::STATUS_PAID,
            'paid_kobo' => 80_000_00,
            'paid_at' => now(),
            'promise_broken_notified_at' => now()->subDays(2),
        ]);

        $scoring = app(PayerBehaviorScoringService::class);
        $promptProfile = $scoring->recalculateForCustomer($business, $promptCustomer);
        $slowProfile = $scoring->recalculateForCustomer($business, $slowCustomer);

        $this->assertSame(CustomerPaymentProfile::TIER_PROMPT, $promptProfile->payer_tier);
        $this->assertSame('email', $promptProfile->best_channel);
        $this->assertSame(14, $promptProfile->best_send_hour);
        $this->assertSame(CustomerPaymentProfile::TIER_SLOW, $slowProfile->payer_tier);

        // Adaptive rule switches WhatsApp rule to customer's best_channel (email) when applicable
        $invOpen = app(InvoiceService::class)->create($business, $promptCustomer, [
            'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(2)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Service C', 'quantity' => 1, 'unit_price_kobo' => 60_000_00]],
        ], $owner);
        $invOpen->update(['status' => Invoice::STATUS_OVERDUE]);

        ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Adaptive Rule',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 1,
            'channel' => 'whatsapp',
            'template_body' => 'Friendly nudge {{invoice_number}}',
            'use_adaptive_timing' => true,
            'bundle_overdue_statements' => false,
            'is_active' => true,
        ]);

        app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertDatabaseHas('chaser_logs', [
            'invoice_id' => $invOpen->id,
            'channel' => 'email',
        ]);

        Sanctum::actingAs($owner);
        $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->getJson('/api/chasers/payer-profiles')
            ->assertOk()
            ->assertJsonCount(2, 'profiles');
    }

    public function test_owner_daily_whatsapp_brief_dispatches_on_local_hour_and_review_button_works(): void
    {
        $this->seedPlatformMessaging();
        Cache::flush();

        $lagosHour = (int) now('Africa/Lagos')->hour;
        $otherHour = ($lagosHour + 5) % 24;

        [$owner1, $bizDue] = $this->createWorkspace([
            'owner_daily_brief_enabled' => true,
            'owner_daily_brief_hour' => $lagosHour,
            'owner_daily_brief_timezone' => 'Africa/Lagos',
        ], [
            'whatsapp_phone' => '+2348039991111',
            'whatsapp_verified_at' => now(),
        ]);

        [, $bizNotDue] = $this->createWorkspace([
            'name' => 'Later Brief Org',
            'owner_daily_brief_enabled' => true,
            'owner_daily_brief_hour' => $otherHour,
            'owner_daily_brief_timezone' => 'Africa/Lagos',
        ], [
            'whatsapp_phone' => '+2348039992222',
            'whatsapp_verified_at' => now(),
        ]);

        $customer = Customer::create([
            'business_id' => $bizDue->id,
            'name' => 'Eko Wholesale',
            'email' => 'ap@ekowholesale.ng',
            'phone' => '+2348037770001',
        ]);

        $overdue = app(InvoiceService::class)->create($bizDue, $customer, [
            'issue_date' => now()->subDays(12)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Stock Batch', 'quantity' => 1, 'unit_price_kobo' => 250_000_00]],
        ], $owner1);
        $overdue->update(['status' => Invoice::STATUS_OVERDUE]);

        $sentPayloads = [];
        Http::fake(function (ClientRequest $req) use (&$sentPayloads) {
            $sentPayloads[] = $req->data();

            return Http::response(['messages' => [['id' => 'wamid.BRIEF_'.count($sentPayloads)]]], 200);
        });

        config()->set('queue.default', 'sync');

        $sentCount = (new SendOwnerDailyBriefJob())->handle(app(OwnerDailyBriefService::class));
        $this->assertSame(1, $sentCount);
        $this->assertSame('2348039991111', $sentPayloads[0]['to'] ?? null);
        $this->assertSame("brief:review_overdue:{$bizDue->uuid}", $sentPayloads[0]['interactive']['action']['buttons'][0]['reply']['id'] ?? null);

        // Repeat in same day/hour is deduped cleanly
        $this->assertSame(0, (new SendOwnerDailyBriefJob())->handle(app(OwnerDailyBriefService::class)));

        // Tapping Review Overdue interactive button triggers overdue list reply
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300999'],
                        'messages' => [[
                            'id' => 'wamid.BRIEF_CLICK_1',
                            'from' => '2348039991111',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => ['id' => "brief:review_overdue:{$bizDue->uuid}", 'title' => 'Review Overdue'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->assertStringContainsString($overdue->invoice_number, (string) ($sentPayloads[1]['interactive']['body']['text'] ?? $sentPayloads[1]['text']['body'] ?? ''));
    }
}
