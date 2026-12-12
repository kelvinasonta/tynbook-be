<?php

namespace Tests\Feature;

use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Notifications\Services\NotificationChannelFactory;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class MessagingAutomationTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $name = 'Lagos Payables Ltd', array $bizOverrides = []): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'email' => 'billing@lagospayables.ng',
            'phone' => '+2348091002000',
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
            'plan' => 'growth',
            ...$bizOverrides,
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update([
            'active_business_id' => $business->id,
            'plan' => (string) ($bizOverrides['plan'] ?? 'growth'),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Tunde Bakare',
            'company_name' => 'Bakare Imports Ltd',
            'email' => 'tunde@bakareimports.ng',
            'phone' => '08031234567',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
            'mark_sent' => true,
            'items' => [
                ['description' => 'Monthly Logistics Retainer', 'quantity' => 1, 'unit_price_kobo' => 150_000_00],
            ],
        ], $owner);

        return [$owner, $business, $customer, $invoice];
    }

    public function test_org_messaging_settings_update_and_secret_redaction(): void
    {
        [$owner, $business] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $waSecret = 'EAAG_raw_whatsapp_secret_token_999';
        $termiiSecret = 'TL_raw_termii_api_key_888';

        $updateRes = $this->putJson('/api/chasers/settings', [
            'whatsapp_token' => $waSecret,
            'whatsapp_phone_number_id' => '987654321012345',
            'whatsapp_api_version' => 'v21.0',
            'whatsapp_template_namespace' => 'collectng_ns',
            'termii_api_key' => $termiiSecret,
            'termii_sender_id' => 'LagosPay',
            'termii_channel' => 'dnd',
            'notification_preferences' => [
                'channels' => ['email' => true, 'whatsapp' => true, 'sms' => false],
                'events' => ['overdue_notice' => true, 'payment_reminder' => true],
            ],
        ])->assertOk();

        $updateRes->assertJsonPath('has_whatsapp_credentials', true)
            ->assertJsonPath('has_termii_credentials', true)
            ->assertJsonPath('whatsapp_phone_number_id', '987654321012345')
            ->assertJsonPath('whatsapp_api_version', 'v21.0')
            ->assertJsonPath('termii_sender_id', 'LagosPay')
            ->assertJsonPath('termii_channel', 'dnd')
            ->assertJsonPath('notification_preferences.channels.sms', false)
            ->assertJsonMissingPath('whatsapp_token')
            ->assertJsonMissingPath('termii_api_key')
            ->assertJsonMissingPath('settings.whatsapp_token')
            ->assertJsonMissingPath('settings.termii_api_key');

        $this->assertStringNotContainsString($waSecret, $updateRes->getContent());
        $this->assertStringNotContainsString($termiiSecret, $updateRes->getContent());

        // GET /api/chasers/settings never exposes raw secrets
        $settingsRes = $this->getJson('/api/chasers/settings')->assertOk();
        $settingsRes->assertJsonPath('has_whatsapp_credentials', true)
            ->assertJsonPath('has_termii_credentials', true)
            ->assertJsonMissingPath('whatsapp_token')
            ->assertJsonMissingPath('termii_api_key')
            ->assertJsonMissingPath('settings.whatsapp_token')
            ->assertJsonMissingPath('settings.termii_api_key');
        $this->assertStringNotContainsString($waSecret, $settingsRes->getContent());
        $this->assertStringNotContainsString($termiiSecret, $settingsRes->getContent());

        // GET /api/organizations and GET /api/organizations/{id} never expose raw secrets
        $orgsRes = $this->getJson('/api/organizations')->assertOk();
        $orgsRes->assertJsonPath('organizations.0.has_whatsapp_credentials', true)
            ->assertJsonPath('organizations.0.has_termii_credentials', true);
        $this->assertStringNotContainsString($waSecret, $orgsRes->getContent());
        $this->assertStringNotContainsString($termiiSecret, $orgsRes->getContent());

        $showOrgRes = $this->getJson("/api/organizations/{$business->uuid}")->assertOk();
        $this->assertStringNotContainsString($waSecret, $showOrgRes->getContent());
        $this->assertStringNotContainsString($termiiSecret, $showOrgRes->getContent());

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'messaging.settings_updated')
                ->exists()
        );

        // Clearing credentials resets boolean indicators
        $this->putJson('/api/chasers/settings', [
            'clear_whatsapp_token' => true,
            'clear_termii_key' => true,
        ])->assertOk()
            ->assertJsonPath('has_whatsapp_credentials', false)
            ->assertJsonPath('has_termii_credentials', false);
    }

    public function test_whatsapp_approved_template_termii_sms_and_email_dispatch(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.approved.001']],
            ], 200),
            'https://api.ng.termii.com/*' => Http::response([
                'message_id' => 'termii.sms.002',
            ], 200),
        ]);

        [$owner, $business, $customer, $invoice] = $this->setupWorkspace('Lagos Payables Ltd', [
            'plan' => 'growth',
            'whatsapp_token' => 'wa_live_secret_123',
            'whatsapp_phone_number_id' => '1122334455',
            'whatsapp_api_version' => 'v20.0',
            'termii_api_key' => 'termii_live_key_456',
            'termii_sender_id' => 'LagosPay',
            'termii_channel' => 'generic',
        ]);
        Sanctum::actingAs($owner);

        // Create approved WhatsApp template rule, Termii SMS rule, and Email rule due today (offset 0)
        $waRuleId = $this->postJson('/api/chasers/rules', [
            'name' => 'Due Today WhatsApp Template',
            'event_type' => 'payment_reminder',
            'trigger_days_offset' => 0,
            'channel' => 'whatsapp',
            'template_body' => 'Hello {{customer_name}}, invoice {{invoice_number}} ({{amount_due}}) is due.',
            'whatsapp_template_name' => 'invoice_due_reminder_ng',
            'whatsapp_template_language' => 'en',
        ])->assertStatus(201)->json('rule.id');

        $smsRuleId = $this->postJson('/api/chasers/rules', [
            'name' => 'Due Today SMS',
            'event_type' => 'payment_reminder',
            'trigger_days_offset' => 0,
            'channel' => 'sms',
            'template_body' => 'Pay invoice {{invoice_number}} ({{amount_due}}) at {{payment_link}}',
        ])->assertStatus(201)->json('rule.id');

        $emailRuleId = $this->postJson('/api/chasers/rules', [
            'name' => 'Due Today Email',
            'event_type' => 'payment_reminder',
            'trigger_days_offset' => 0,
            'channel' => 'email',
            'template_body' => 'Reminder for {{invoice_number}}: {{amount_due}} due today.',
        ])->assertStatus(201)->json('rule.id');

        $this->postJson('/api/chasers/run')
            ->assertOk()
            ->assertJsonPath('dispatched_count', 3);

        Http::assertSent(function (ClientRequest $request) {
            if (! str_contains($request->url(), 'graph.facebook.com/v20.0/1122334455/messages')) {
                return false;
            }

            $data = $request->data();

            return $request->hasHeader('Authorization', 'Bearer wa_live_secret_123')
                && ($data['to'] ?? null) === '2348031234567'
                && ($data['type'] ?? null) === 'template'
                && ($data['template']['name'] ?? null) === 'invoice_due_reminder_ng'
                && ($data['template']['language']['code'] ?? null) === 'en'
                && ($data['template']['components'][0]['type'] ?? null) === 'body';
        });

        Http::assertSent(function (ClientRequest $request) use ($invoice) {
            if (! str_contains($request->url(), 'api.ng.termii.com/api/sms/send')) {
                return false;
            }

            $data = $request->data();

            return ($data['api_key'] ?? null) === 'termii_live_key_456'
                && ($data['from'] ?? null) === 'LagosPay'
                && ($data['to'] ?? null) === '2348031234567'
                && str_contains((string) ($data['sms'] ?? ''), $invoice->invoice_number);
        });

        Mail::assertSent(InvoiceChaserMail::class, function (InvoiceChaserMail $mail) use ($customer) {
            return $mail->hasTo($customer->email);
        });

        $waRuleDbId = \Modules\Notifications\Models\ChaserRule::where('uuid', $waRuleId)->value('id');
        $smsRuleDbId = \Modules\Notifications\Models\ChaserRule::where('uuid', $smsRuleId)->value('id');
        $emailRuleDbId = \Modules\Notifications\Models\ChaserRule::where('uuid', $emailRuleId)->value('id');

        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'chaser_rule_id' => $waRuleDbId,
            'channel' => 'whatsapp',
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'whatsapp_cloud',
            'provider_message_id' => 'wamid.approved.001',
        ]);

        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'chaser_rule_id' => $smsRuleDbId,
            'channel' => 'sms',
            'status' => ChaserLog::STATUS_SENT,
            'provider' => 'termii',
            'provider_message_id' => 'termii.sms.002',
        ]);

        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'chaser_rule_id' => $emailRuleDbId,
            'channel' => 'email',
            'status' => ChaserLog::STATUS_SENT,
        ]);
    }

    public function test_job_idempotency_transient_500_retries_and_manual_log_retry(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $waSecret = 'wa_secret_should_not_leak_in_errors';
        [$owner, $business, $customer, $invoice] = $this->setupWorkspace('Lagos Payables Ltd', [
            'whatsapp_token' => $waSecret,
            'whatsapp_phone_number_id' => '5566778899',
        ]);
        Sanctum::actingAs($owner);

        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['message' => "Gateway error with token {$waSecret}"]], 500)
                ->push(['error' => ['message' => 'Upstream timeout']], 502)
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['messages' => [['id' => 'wamid.recovered.777']]], 200),
        ]);

        $log = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'event_type' => 'payment_reminder',
            'idempotency_key' => sha1('retry-test-'.$invoice->id),
            'recipient' => '2348031234567',
            'message_preview' => 'Friendly payment reminder',
            'status' => ChaserLog::STATUS_QUEUED,
            'attempts' => 0,
            'sent_at' => now(),
        ]);

        $factory = app(NotificationChannelFactory::class);

        // Attempt 1 (transient 500) -> increments attempts=1, remains queued with next_retry_at
        try {
            (new SendChaserNotificationJob($log->id, 'http://localhost:5173'))->handle($factory);
            $this->fail('Expected RuntimeException on 500 error');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }

        $log->refresh();
        $this->assertSame(1, $log->attempts);
        $this->assertSame(ChaserLog::STATUS_QUEUED, $log->status);
        $this->assertNotNull($log->next_retry_at);
        $this->assertStringNotContainsString($waSecret, (string) $log->error_message);

        // Attempt 2 (transient 502) -> attempts=2, still queued
        try {
            (new SendChaserNotificationJob($log->id, 'http://localhost:5173'))->handle($factory);
            $this->fail('Expected RuntimeException on 502 error');
        } catch (RuntimeException) {
        }

        $log->refresh();
        $this->assertSame(2, $log->attempts);
        $this->assertSame(ChaserLog::STATUS_QUEUED, $log->status);

        // Attempt 3 (final attempt transient 503) -> marks status=failed, clears next_retry_at
        try {
            (new SendChaserNotificationJob($log->id, 'http://localhost:5173'))->handle($factory);
            $this->fail('Expected RuntimeException on 503 error');
        } catch (RuntimeException) {
        }

        $log->refresh();
        $this->assertSame(3, $log->attempts);
        $this->assertSame(ChaserLog::STATUS_FAILED, $log->status);
        $this->assertNull($log->next_retry_at);

        // Manual retry via POST /api/chasers/logs/{id}/retry succeeds on the 4th HTTP response (200)
        $retryRes = $this->postJson("/api/chasers/logs/{$log->uuid}/retry")
            ->assertOk();

        $retryRes->assertJsonPath('log.status', ChaserLog::STATUS_SENT)
            ->assertJsonPath('log.provider_message_id', 'wamid.recovered.777');

        $log->refresh();
        $this->assertSame(4, $log->attempts);
        $this->assertSame(ChaserLog::STATUS_SENT, $log->status);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'messaging.log_retried')
                ->exists()
        );

        // Idempotency: running SendChaserNotificationJob twice more on a 'sent' log NEVER sends duplicates
        Http::assertSentCount(4);
        (new SendChaserNotificationJob($log->id, 'http://localhost:5173'))->handle($factory);
        (new SendChaserNotificationJob($log->id, 'http://localhost:5173'))->handle($factory);
        Http::assertSentCount(4);
        $this->assertSame(4, $log->fresh()->attempts);

        // Retrying an already-sent log via API is rejected (422)
        $this->postJson("/api/chasers/logs/{$log->uuid}/retry")->assertStatus(422);

        // Also verify a 'logged' ChaserLog is never re-dispatched by SendChaserNotificationJob
        $loggedLog = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'channel' => 'email',
            'event_type' => 'payment_reminder',
            'idempotency_key' => sha1('already-logged-'.$invoice->id),
            'recipient' => $customer->email,
            'message_preview' => 'Already logged',
            'status' => ChaserLog::STATUS_LOGGED,
            'attempts' => 1,
            'sent_at' => now(),
        ]);

        (new SendChaserNotificationJob($loggedLog->id, 'http://localhost:5173'))->handle($factory);
        Mail::assertNothingSent();
        $this->assertSame(1, $loggedLog->fresh()->attempts);
    }

    public function test_org_and_customer_opt_out_skip_blocked_channels_cleanly(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.x']]], 200),
            'https://api.ng.termii.com/*' => Http::response(['message_id' => 'termii.x'], 200),
        ]);

        [$owner, $business, $customer, $invoice] = $this->setupWorkspace('Lagos Payables Ltd', [
            'whatsapp_token' => 'wa_token_optout',
            'whatsapp_phone_number_id' => '12345',
            'termii_api_key' => 'termii_optout',
        ]);
        Sanctum::actingAs($owner);

        // Org disables SMS channel globally
        $this->putJson('/api/chasers/settings', [
            'notification_preferences' => [
                'channels' => ['email' => true, 'whatsapp' => true, 'sms' => false],
            ],
        ])->assertOk();

        // Customer opts out of WhatsApp only
        $this->putJson("/api/customers/{$customer->uuid}/communication-preferences", [
            'opt_out' => false,
            'channels' => [
                'email' => true,
                'whatsapp' => false,
                'sms' => true,
            ],
            'preferred_channel' => 'email',
        ])->assertOk()
            ->assertJsonPath('communication_preferences.channels.whatsapp', false);

        $dispatcher = app(MessagingDispatchService::class);
        $results = $dispatcher->dispatchEvent(
            $business->fresh(),
            $invoice->fresh(['customer', 'business']),
            'payment_reminder',
            ['email', 'whatsapp', 'sms'],
            'http://localhost:5173',
            ['unique_scope' => 'opt-out-check-1']
        );

        $this->assertSame('skipped', $results['sms']['status']);
        $this->assertStringContainsString('organization', strtolower($results['sms']['reason']));

        $this->assertSame('skipped', $results['whatsapp']['status']);
        $this->assertStringContainsString('opted out', strtolower($results['whatsapp']['reason']));

        $this->assertSame(ChaserLog::STATUS_SENT, $results['email']['status']);

        Http::assertNothingSent();
        Mail::assertSentCount(1);

        // Customer full opt_out=true blocks even email
        $this->putJson("/api/customers/{$customer->uuid}/communication-preferences", [
            'opt_out' => true,
        ])->assertOk();

        $results2 = $dispatcher->dispatchEvent(
            $business->fresh(),
            $invoice->fresh(['customer', 'business']),
            'overdue_notice',
            ['email', 'whatsapp', 'sms'],
            'http://localhost:5173',
            ['unique_scope' => 'opt-out-check-2']
        );

        $this->assertSame('skipped', $results2['email']['status']);
        $this->assertSame('skipped', $results2['whatsapp']['status']);
        $this->assertSame('skipped', $results2['sms']['status']);
        Mail::assertSentCount(1);
    }

    public function test_customer_communication_history_enforces_tenant_isolation(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        [$ownerA, $businessA, $customerA, $invoiceA] = $this->setupWorkspace('Tenant Alpha');
        [$ownerB] = $this->setupWorkspace('Tenant Beta');

        app(MessagingDispatchService::class)->dispatchEvent(
            $businessA,
            $invoiceA,
            'invoice_delivery',
            ['email'],
            'http://localhost:5173',
            ['unique_scope' => 'history-1']
        );

        Sanctum::actingAs($ownerA);
        $historyRes = $this->getJson("/api/customers/{$customerA->uuid}/communications")
            ->assertOk();

        $historyRes->assertJsonPath('customer_id', $customerA->id)
            ->assertJsonCount(1, 'logs')
            ->assertJsonPath('logs.0.event_type', 'invoice_delivery');

        // Cross-tenant isolation: Tenant B cannot view or update Tenant A's customer communications
        Sanctum::actingAs($ownerB);
        $this->getJson("/api/customers/{$customerA->uuid}/communications")->assertNotFound();
        $this->putJson("/api/customers/{$customerA->uuid}/communication-preferences", [
            'opt_out' => true,
        ])->assertNotFound();
        $this->withHeaders(['X-Organization-Id' => (string) $businessA->id])
            ->getJson("/api/customers/{$customerA->uuid}/communications")
            ->assertForbidden();
    }

    public function test_per_invoice_chaser_pause_skips_automated_chasers(): void
    {
        Mail::fake();
        [$owner, $business, $customer, $invoice] = $this->setupWorkspace('Chaser Mute Co');
        $invoice->update(['due_date' => now()->subDays(1)->toDateString()]);

        Sanctum::actingAs($owner);
        $this->patchJson("/api/invoices/{$invoice->uuid}/chaser-pause", [
            'chaser_paused' => true,
        ])
            ->assertOk()
            ->assertJsonPath('invoice.chaser_paused', true);

        $dispatched = app(\Modules\Invoicing\Services\ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(0, $dispatched);
    }

    public function test_starter_plan_blocks_custom_chaser_rules_but_allows_dispatch_logs(): void
    {
        [$owner] = $this->setupWorkspace('Starter Chaser Co', ['plan' => 'starter']);
        Sanctum::actingAs($owner);

        $this->getJson('/api/chasers/logs')->assertOk();

        $this->postJson('/api/chasers/rules', [
            'name' => 'Custom 14d Rule',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 14,
            'channel' => 'email',
            'template_body' => 'Reminder for {{invoice_number}}',
        ])
            ->assertStatus(402)
            ->assertJsonPath('upgrade_required', true);
    }
}
