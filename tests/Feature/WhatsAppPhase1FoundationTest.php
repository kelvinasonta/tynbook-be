<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Jobs\ProcessWhatsAppWebhookJob;
use Modules\Notifications\Models\WhatsAppOutboundDispatch;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Notifications\Models\WhatsAppWebhookEvent;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class WhatsAppPhase1FoundationTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspace(array $bizOverrides = []): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Ikeja Commerce Ltd',
            'email' => 'finance@ikejacommerce.ng',
            'phone' => '+2348031002000',
            'default_vat_rate' => 7.5,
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

        return [$owner, $business];
    }

    public function test_three_tier_whatsapp_and_termii_credential_fallback(): void
    {
        config()->set('services.whatsapp.token', 'env-wa-token');
        config()->set('services.whatsapp.phone_number_id', '999000111');
        config()->set('services.whatsapp.app_secret', 'env-app-secret');
        config()->set('services.termii.api_key', 'env-termii-key');

        [, $business] = $this->createWorkspace();
        $resolver = app(WhatsAppCredentialResolver::class);
        $resolver->forgetCache();

        // Tier 3: .env fallback
        $waEnv = $resolver->resolveWhatsApp($business);
        $this->assertSame('env', $waEnv['source']);
        $this->assertSame('env-wa-token', $waEnv['token']);
        $this->assertSame('env-termii-key', $resolver->resolveTermii($business)['api_key']);

        // Tier 2: PlatformSetting overrides .env
        PlatformSetting::create([
            'key' => 'whatsapp_default',
            'value' => [
                'enabled' => true,
                'phone_number_id' => '111222333444',
                'access_token' => Crypt::encryptString('platform-wa-token'),
                'app_secret' => Crypt::encryptString('platform-app-secret'),
                'verify_token' => Crypt::encryptString('platform-verify-token'),
                'api_version' => 'v21.0',
            ],
        ]);
        PlatformSetting::create([
            'key' => 'termii_default',
            'value' => [
                'enabled' => true,
                'sender_id' => 'TynPlat',
                'channel' => 'dnd',
                'api_key' => Crypt::encryptString('platform-termii-key'),
            ],
        ]);
        $resolver->forgetCache();

        $waPlat = $resolver->resolveWhatsApp($business);
        $this->assertSame('platform_default', $waPlat['source']);
        $this->assertSame('platform-wa-token', $waPlat['token']);
        $this->assertSame('111222333444', $waPlat['phone_number_id']);
        $this->assertSame('platform_default', $resolver->resolveTermii($business)['source']);
        $this->assertSame('platform-termii-key', $resolver->resolveTermii($business)['api_key']);

        // Tier 1: Workspace BYO overrides PlatformSetting (in auto/custom mode)
        $business->update([
            'whatsapp_mode' => 'custom',
            'whatsapp_phone_number_id' => '555666777888',
            'whatsapp_token' => 'biz-wa-token',
            'whatsapp_app_secret' => 'biz-app-secret',
            'termii_api_key' => 'biz-termii-key',
        ]);

        $waBiz = $resolver->resolveWhatsApp($business->fresh());
        $this->assertSame('custom', $waBiz['source']);
        $this->assertSame('biz-wa-token', $waBiz['token']);
        $this->assertSame('biz-app-secret', $waBiz['app_secret']);
        $this->assertSame('biz-termii-key', $resolver->resolveTermii($business->fresh())['api_key']);

        // Explicitly forcing platform_default skips BYO token
        $business->update(['whatsapp_mode' => 'platform_default']);
        $waForcedPlat = $resolver->resolveWhatsApp($business->fresh());
        $this->assertSame('platform_default', $waForcedPlat['source']);
        $this->assertSame('platform-wa-token', $waForcedPlat['token']);
    }

    public function test_super_admin_settings_encrypts_and_masks_whatsapp_and_termii_defaults(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'is_super_admin' => true,
        ]);
        Sanctum::actingAs($admin);

        $put = $this->putJson('/api/admin/settings', [
            'settings' => [
                'whatsapp_default' => [
                    'enabled' => true,
                    'phone_number_id' => '888777666555',
                    'waba_id' => '777888999',
                    'api_version' => 'v21.0',
                    'access_token' => 'EAAGSuperSecretToken12345',
                    'app_secret' => 'super-meta-secret-9999',
                    'verify_token' => 'verify-tynbook-8888',
                ],
                'termii_default' => [
                    'enabled' => true,
                    'sender_id' => 'TynBook',
                    'channel' => 'dnd',
                    'api_key' => 'TLSuperSecretTermiiKey7777',
                ],
            ],
        ]);

        $put->assertOk();
        $put->assertJsonMissing(['EAAGSuperSecretToken12345', 'super-meta-secret-9999', 'verify-tynbook-8888', 'TLSuperSecretTermiiKey7777']);
        $put->assertJsonPath('settings.whatsapp_default.has_access_token', true);
        $put->assertJsonPath('settings.whatsapp_default.access_token_masked', 'EAA...2345');
        $put->assertJsonPath('settings.termii_default.has_api_key', true);
        $put->assertJsonPath('settings.termii_default.api_key_masked', 'TLS...7777');

        // Confirm raw values in DB are encrypted and PhoneRoute synced
        $rawWa = PlatformSetting::where('key', 'whatsapp_default')->first()?->value;
        $this->assertNotSame('EAAGSuperSecretToken12345', $rawWa['access_token'] ?? null);
        $this->assertDatabaseHas('whatsapp_phone_routes', [
            'phone_number_id' => '888777666555',
            'is_platform_default' => true,
            'is_active' => true,
        ]);

        // GET endpoint also never leaks plaintext secrets
        $get = $this->getJson('/api/admin/settings');
        $get->assertOk();
        $get->assertJsonMissing(['EAAGSuperSecretToken12345', 'super-meta-secret-9999', 'TLSuperSecretTermiiKey7777']);
    }

    public function test_test_whatsapp_endpoint_uses_effective_credentials_and_handles_meta_errors(): void
    {
        [$owner, $business] = $this->createWorkspace([
            'whatsapp_mode' => 'platform_default',
        ]);
        PlatformSetting::create([
            'key' => 'whatsapp_default',
            'value' => [
                'enabled' => true,
                'phone_number_id' => '1122334455',
                'access_token' => Crypt::encryptString('plat-secret-token-xyz'),
                'api_version' => 'v21.0',
            ],
        ]);
        app(WhatsAppCredentialResolver::class)->forgetCache();

        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.TEST_OK_001']]], 200)
                ->push(['error' => ['message' => 'Invalid OAuth token plat-secret-token-xyz']], 401),
        ]);

        Sanctum::actingAs($owner);

        $ok = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/integrations/whatsapp/test', [
                'to_phone' => '08031234567',
            ]);

        $ok->assertOk();
        $ok->assertJsonPath('wamid', 'wamid.TEST_OK_001');
        $ok->assertJsonPath('mode', 'platform_default');
        $ok->assertJsonPath('to_phone', '+2348031234567');

        $this->assertDatabaseHas('whatsapp_outbound_dispatches', [
            'wamid' => 'wamid.TEST_OK_001',
            'business_id' => $business->id,
            'dispatch_type' => 'test',
            'recipient_phone' => '+2348031234567',
            'meta_status' => 'sent',
        ]);

        Http::assertSent(fn (ClientRequest $req) => str_contains($req->url(), '1122334455/messages')
            && $req['to'] === '2348031234567');

        // Failure case redacts token and returns 422
        $fail = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/integrations/whatsapp/test', [
                'to_phone' => '+2348031234567',
            ]);

        $fail->assertStatus(422);
        $fail->assertJsonMissing(['plat-secret-token-xyz']);
    }

    public function test_whatsapp_webhook_verification_hmac_idempotency_and_status_progression(): void
    {
        Queue::fake();

        [, $byoBusiness] = $this->createWorkspace([
            'whatsapp_mode' => 'custom',
            'whatsapp_phone_number_id' => '9988776655',
            'whatsapp_token' => 'byo-token-123',
            'whatsapp_app_secret' => 'byo-meta-secret',
        ]);
        WhatsAppPhoneRoute::create([
            'phone_number_id' => '9988776655',
            'business_id' => $byoBusiness->id,
            'is_platform_default' => false,
            'is_active' => true,
        ]);

        PlatformSetting::create([
            'key' => 'whatsapp_default',
            'value' => [
                'enabled' => true,
                'phone_number_id' => '100200300',
                'access_token' => Crypt::encryptString('plat-token'),
                'app_secret' => Crypt::encryptString('platform-meta-secret'),
                'verify_token' => Crypt::encryptString('my-verify-secret'),
            ],
        ]);
        app(WhatsAppCredentialResolver::class)->forgetCache();

        // GET verify: invalid vs valid
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')
            ->assertStatus(403);

        $verify = $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=my-verify-secret&hub.challenge=987654');
        $verify->assertOk();
        $verify->assertSeeText('987654');

        // POST rejects missing/bad signature
        $inboundPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '9988776655'],
                        'messages' => [[
                            'id' => 'wamid.INBOUND_001',
                            'from' => '2348031234567',
                            'type' => 'text',
                            'text' => ['body' => 'pending'],
                        ]],
                    ],
                ]],
            ]],
        ];
        $rawBody = json_encode($inboundPayload, JSON_THROW_ON_ERROR);

        $this->postJson('/api/webhooks/whatsapp', $inboundPayload)->assertStatus(401);

        // Wrong secret (platform secret against BYO phone_number_id) must fail
        $badSig = 'sha256=' . hash_hmac('sha256', $rawBody, 'platform-meta-secret');
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $badSig,
        ], $rawBody)->assertStatus(401);

        // Correct BYO app secret succeeds & deduplicates wamid retries
        $goodByoSig = 'sha256=' . hash_hmac('sha256', $rawBody, 'byo-meta-secret');
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $goodByoSig,
        ], $rawBody)->assertOk();

        // Replay exact same wamid
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $goodByoSig,
        ], $rawBody)->assertOk();

        Queue::assertPushed(ProcessWhatsAppWebhookJob::class, 1);
        $this->assertSame(1, WhatsAppWebhookEvent::where('wamid', 'wamid.INBOUND_001')->count());

        $this->assertSame('queued', $dispatch = WhatsAppOutboundDispatch::create([
            'wamid' => 'wamid.OUTBOUND_55',
            'business_id' => $byoBusiness->id,
            'phone_number_id' => '100200300',
            'recipient_phone' => '+2348031234567',
            'dispatch_type' => 'chaser',
            'meta_status' => 'queued',
        ])->meta_status);

        foreach (['sent', 'delivered', 'read'] as $idx => $state) {
            $statusItem = [
                'id' => 'wamid.OUTBOUND_55',
                'status' => $state,
                'timestamp' => (string) (1760000000 + ($idx * 10)),
            ];
            $statusPayload = json_encode([
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'changes' => [[
                        'value' => [
                            'metadata' => ['phone_number_id' => '100200300'],
                            'statuses' => [$statusItem],
                        ],
                    ]],
                ]],
            ], JSON_THROW_ON_ERROR);

            $platSig = 'sha256=' . hash_hmac('sha256', $statusPayload, 'platform-meta-secret');
            $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $platSig,
            ], $statusPayload)->assertOk();

            (new \Modules\Notifications\Jobs\ProcessWhatsAppStatusJob('100200300', $statusItem))->handle();
        }

        Queue::assertPushed(\Modules\Notifications\Jobs\ProcessWhatsAppStatusJob::class, 3);

        $dispatch = WhatsAppOutboundDispatch::where('wamid', 'wamid.OUTBOUND_55')->firstOrFail();
        $this->assertSame('read', $dispatch->meta_status);
        $this->assertNotNull($dispatch->sent_at);
        $this->assertNotNull($dispatch->delivered_at);
        $this->assertNotNull($dispatch->read_at);
    }

    public function test_workspace_flutterwave_configuration_secret_redaction_and_public_checkout(): void
    {
        [$owner, $business] = $this->createWorkspace();
        Sanctum::actingAs($owner);

        $save = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->putJson("/api/organizations/{$business->uuid}", [
                'name' => $business->name,
                'default_vat_rate' => 7.5,
                'default_wht_rate' => 0,
                'invoice_prefix' => 'INV',
                'preferred_payment_gateway' => 'flutterwave',
                'flutterwave_public_key' => 'FLWPUBK_TEST-12345',
                'flutterwave_secret_key' => 'FLWSECK_TEST-TOPSECRET',
                'flutterwave_encryption_key' => 'FLWENCK_TEST-ENCSECRET',
                'flutterwave_webhook_secret' => 'flw-webhook-hash-secret',
            ]);

        $save->assertOk();
        $save->assertJsonMissing(['FLWSECK_TEST-TOPSECRET', 'FLWENCK_TEST-ENCSECRET', 'flw-webhook-hash-secret']);
        $save->assertJsonPath('business.preferred_payment_gateway', 'flutterwave');
        $save->assertJsonPath('business.has_flutterwave_credentials', true);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Amina Stores',
            'email' => 'amina@stores.ng',
            'phone' => '+2348039990000',
        ]);
        $invoice = app(\Modules\Invoicing\Services\InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'mark_sent' => true,
            'items' => [
                ['description' => 'Advisory Retainer', 'quantity' => 1, 'unit_price_kobo' => 500000],
            ],
        ], $owner);

        $public = $this->getJson("/api/public/invoices/{$invoice->public_token}");
        $public->assertOk();
        $public->assertJsonMissing(['FLWSECK_TEST-TOPSECRET', 'FLWENCK_TEST-ENCSECRET', 'flw-webhook-hash-secret']);
        $public->assertJsonPath('online_payment.enabled', true);
        $public->assertJsonPath('online_payment.provider', 'flutterwave');

        Http::fake([
            'https://api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/abc123'],
            ], 200),
        ]);

        $checkout = $this->postJson("/api/public/invoices/{$invoice->public_token}/checkout", [
            'provider' => 'flutterwave',
            'email' => 'amina@stores.ng',
        ]);
        $checkout->assertCreated();
        $checkout->assertJsonPath('provider', 'flutterwave');
        $checkout->assertJsonPath('authorization_url', 'https://checkout.flutterwave.com/v3/hosted/pay/abc123');
    }
}
