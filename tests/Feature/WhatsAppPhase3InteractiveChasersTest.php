<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Events\PromiseToPayBroken;
use Modules\Invoicing\Events\PromiseToPayRecorded;
use Modules\Invoicing\Jobs\CheckBrokenPromisesJob;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\ChaserService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Assistant\Models\CopilotSession;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Payments\Events\WhatsAppTransferProofReceived;
use Modules\Payments\Models\Payment;
use Modules\Documents\Models\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class WhatsAppPhase3InteractiveChasersTest extends TestCase
{
    use RefreshDatabase;

    private function seedPlatformWhatsApp(string $appSecret = 'plat-sec-3'): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'whatsapp_default'],
            [
                'value' => [
                    'enabled' => true,
                    'phone_number_id' => '100200300555',
                    'access_token' => Crypt::encryptString('plat-token-phase3'),
                    'app_secret' => Crypt::encryptString($appSecret),
                    'verify_token' => Crypt::encryptString('plat-verify'),
                    'api_version' => 'v21.0',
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
            'name' => 'Kano Textile Traders',
            'email' => 'accounts@kanotextile.ng',
            'phone' => '+2348031009999',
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

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Sadiq Retail',
            'email' => 'sadiq@retail.ng',
            'phone' => '+2348038881111',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'mark_sent' => true,
            'items' => [
                ['description' => 'Cotton Bales', 'quantity' => 2, 'unit_price_kobo' => 150_000_00],
            ],
        ], $owner);
        $invoice->update(['status' => Invoice::STATUS_OVERDUE]);

        return [$owner, $business, $customer, $invoice->fresh('customer')];
    }

    private function dispatchWebhook(array $payload, string $secret = 'plat-sec-3'): void
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $secret);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $raw)->assertOk();
    }

    public function test_interactive_template_chaser_dispatch_and_delivery_status_updates(): void
    {
        $this->seedPlatformWhatsApp();
        [, $business, , $invoice] = $this->createWorkspace();

        ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Overdue WhatsApp Template',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 1,
            'channel' => 'whatsapp',
            'template_body' => 'Hello {{customer_name}}, invoice {{invoice_number}} ({{amount_due}}) is overdue.',
            'whatsapp_template_name' => 'tynbook_invoice_reminder_v1',
            'whatsapp_template_language' => 'en',
            'is_active' => true,
        ]);

        $captured = [];
        Http::fake(function (ClientRequest $req) use (&$captured) {
            $captured[] = $req->data();

            return Http::response(['messages' => [['id' => 'wamid.TEMPLATE_1']]], 200);
        });

        config()->set('queue.default', 'sync');

        $count = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(1, $count);

        $log = ChaserLog::where('invoice_id', $invoice->id)->latest('id')->firstOrFail();
        $this->assertSame('wamid.TEMPLATE_1', $log->wamid);
        $this->assertSame('sent', $log->delivery_status);
        $this->assertSame('tynbook_invoice_reminder_v1', $captured[0]['template']['name'] ?? null);
        $this->assertSame("chaser:proof:{$invoice->uuid}", $captured[0]['template']['components'][2]['parameters'][0]['payload'] ?? null);
        $this->assertSame("chaser:defer:{$invoice->uuid}", $captured[0]['template']['components'][3]['parameters'][0]['payload'] ?? null);

        // Delivery + read webhooks update ChaserLog
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'statuses' => [
                            ['id' => 'wamid.TEMPLATE_1', 'status' => 'delivered', 'timestamp' => '1760000100'],
                            ['id' => 'wamid.TEMPLATE_1', 'status' => 'read', 'timestamp' => '1760000200'],
                        ],
                    ],
                ]],
            ]],
        ]);

        $log->refresh();
        $this->assertSame('read', $log->delivery_status);
        $this->assertNotNull($log->delivered_at);
        $this->assertNotNull($log->read_at);
    }

    public function test_customer_uploads_transfer_proof_via_whatsapp_with_mime_and_size_guards(): void
    {
        $this->seedPlatformWhatsApp();
        Storage::fake('s3');
        config()->set('filesystems.private_disk', 's3');

        [, $business, , $invoice] = $this->createWorkspace();

        Event::fake([WhatsAppTransferProofReceived::class]);
        config()->set('queue.default', 'sync');

        $jpegBytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

        Http::fake([
            'https://graph.facebook.com/v21.0/media-bad-exe' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/bad.exe',
                'mime_type' => 'application/x-msdownload',
                'file_size' => 1024,
            ], 200),
            'https://graph.facebook.com/v21.0/media-good-jpg' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/receipt.jpg',
                'mime_type' => 'image/jpeg',
                'file_size' => strlen($jpegBytes),
            ], 200),
            'https://lookaside.fbsbx.com/receipt.jpg' => Http::response($jpegBytes, 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.CUST_OUT']]], 200),
        ]);

        // Step 1: Customer taps Upload Transfer Proof button
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'messages' => [[
                            'id' => 'wamid.BTN_PROOF_1',
                            'from' => '2348038881111',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => ['id' => "chaser:proof:{$invoice->uuid}", 'title' => 'Upload Proof'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->assertDatabaseHas('copilot_sessions', [
            'actor_type' => CopilotSession::ACTOR_CUSTOMER,
            'phone' => '+2348038881111',
            'state' => 'awaiting_transfer_proof',
        ]);

        // Step 2a: Disallowed MIME (.exe) rejected cleanly
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'messages' => [[
                            'id' => 'wamid.PROOF_BAD',
                            'from' => '2348038881111',
                            'type' => 'document',
                            'document' => ['id' => 'media-bad-exe', 'mime_type' => 'application/x-msdownload'],
                        ]],
                    ],
                ]],
            ]],
        ]);
        $this->assertSame(0, Payment::where('invoice_id', $invoice->id)->count());

        // Step 2b: Valid JPEG receipt stored in Vault + Payment created
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'messages' => [[
                            'id' => 'wamid.PROOF_GOOD',
                            'from' => '2348038881111',
                            'type' => 'image',
                            'image' => ['id' => 'media-good-jpg', 'caption' => 'Paid via GTBank transfer'],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertNotNull($payment->proof_document_uuid);

        app(TenantDatabaseManager::class)->runForBusiness($business->fresh(), function () use ($payment): void {
            $this->assertDatabaseHas('company_documents', [
                'id' => (int) $payment->proof_document_uuid,
                'folder' => 'transfer-proofs',
            ], 'tenant');
        });

        Event::assertDispatched(WhatsAppTransferProofReceived::class);
    }

    public function test_promise_to_pay_pauses_chasers_and_broken_promises_alert_owner(): void
    {
        $this->seedPlatformWhatsApp();
        Mail::fake();
        [$owner, $business, , $invoice] = $this->createWorkspace([], [
            'whatsapp_phone' => '+2348031009999',
            'whatsapp_verified_at' => now(),
        ]);

        ChaserRule::create([
            'business_id' => $business->id,
            'name' => 'Daily Overdue Nudge',
            'event_type' => 'overdue_notice',
            'trigger_days_offset' => 1,
            'channel' => 'email',
            'template_body' => 'Friendly reminder for {{invoice_number}}',
            'is_active' => true,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.PROMISE_OUT']]], 200),
        ]);

        config()->set('queue.default', 'sync');

        // 1. Customer taps Need More Time -> In 3 Days
        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'messages' => [[
                            'id' => 'wamid.DEFER_BTN',
                            'from' => '2348038881111',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => ['id' => "chaser:defer:{$invoice->uuid}", 'title' => 'Need More Time'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->dispatchWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300555'],
                        'messages' => [[
                            'id' => 'wamid.DEFER_PICK_3',
                            'from' => '2348038881111',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => ['id' => "chaser:defer_pick:{$invoice->uuid}:3", 'title' => 'In 3 Days'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $invoice->refresh();
        $this->assertNotNull($invoice->promised_pay_date);

        // ChaserService MUST skip invoice while promised_pay_date >= today
        $dispatchedWhilePaused = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(0, $dispatchedWhilePaused);

        // GET /api/chasers/promises exposes active promise
        Sanctum::actingAs($owner);
        $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->getJson('/api/chasers/promises?state=active')
            ->assertOk()
            ->assertJsonCount(1, 'promises');

        // 2. Simulate promised date passing unpaid -> CheckBrokenPromisesJob fires PromiseToPayBroken & resumes chasers
        $invoice->update(['promised_pay_date' => now()->subDay()->toDateString()]);

        Event::fake([PromiseToPayBroken::class]);
        $brokenCount = (new CheckBrokenPromisesJob($business->id))->handle(app(AuditLogger::class));
        $this->assertSame(1, $brokenCount);
        Event::assertDispatched(PromiseToPayBroken::class);

        $this->assertNotNull($invoice->fresh()->promise_broken_notified_at);

        // Chasers now resume automatically
        $resumed = app(ChaserService::class)->runAutomatedChasers($business);
        $this->assertSame(1, $resumed);
    }
}
