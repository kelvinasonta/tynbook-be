<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Jobs\ProcessWhatsAppWebhookJob;
use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Models\ChaserLog;
use Modules\Assistant\Models\CopilotSession;
use Modules\Notifications\Models\WhatsAppVerificationOtp;
use Modules\Notifications\Services\AudioTranscriptionService;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Workspace\Models\ApprovalPolicy;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class WhatsAppPhase2CopilotTest extends TestCase
{
    use RefreshDatabase;

    private function seedPlatformWhatsApp(string $appSecret = 'plat-secret-123'): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'whatsapp_default'],
            [
                'value' => [
                    'enabled' => true,
                    'phone_number_id' => '100200300400',
                    'access_token' => Crypt::encryptString('plat-token-xyz'),
                    'app_secret' => Crypt::encryptString($appSecret),
                    'verify_token' => Crypt::encryptString('plat-verify'),
                    'api_version' => 'v21.0',
                ],
            ]
        );
        app(WhatsAppCredentialResolver::class)->forgetCache();
    }

    private function createStaffWorkspace(
        string $roleSlug = 'owner',
        array $bizOverrides = [],
        array $userOverrides = [],
    ): array {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            ...$userOverrides,
        ]);

        $owner = $roleSlug === 'owner' ? $user : User::factory()->create(['email_verified_at' => now()]);

        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $bizOverrides['name'] ?? 'Dangote Distributors Hub',
            'email' => 'ops@hub.ng',
            'phone' => '+2348031000000',
            'vat_registered' => true,
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'plan' => 'growth',
            'whatsapp_mode' => 'platform_default',
            ...$bizOverrides,
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        if ($roleSlug !== 'owner') {
            $ownerRole = $roles->resolveRole($business, 'owner');
            $business->users()->attach($owner->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
        }

        $targetRole = $roles->resolveRole($business, $roleSlug);
        $business->users()->attach($user->id, [
            'role' => $roleSlug,
            'role_id' => $targetRole?->id,
            'status' => 'active',
        ]);
        $user->update([
            'active_business_id' => $business->id,
            'whatsapp_active_business_id' => $business->id,
            'plan' => $business->plan,
        ]);

        return [$user->fresh(), $business, $owner];
    }

    private function dispatchWebhookMessage(array $message, string $appSecret = 'plat-secret-123'): void
    {
        $payload = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300400'],
                        'messages' => [$message],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $sig = 'sha256='.hash_hmac('sha256', $payload, $appSecret);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $payload)->assertOk();
    }

    public function test_staff_otp_request_verification_lockout_and_unlink(): void
    {
        $this->seedPlatformWhatsApp();
        [$user, $business] = $this->createStaffWorkspace('owner');

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OTP_1']]], 200),
        ]);

        Sanctum::actingAs($user);

        // Request OTP
        $req = $this->postJson('/api/account/whatsapp/request-otp', [
            'phone' => '08031234567',
        ]);
        $req->assertOk();
        $req->assertJsonPath('phone', '+2348031234567');

        // Replace OTP with known code to test bad attempts & valid verify
        $otp = WhatsAppVerificationOtp::where('user_id', $user->id)->firstOrFail();
        $otp->update(['code_hash' => Hash::make('482910'), 'attempts' => 0]);

        // 5 failed attempts lock out the OTP
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/account/whatsapp/verify-otp', [
                'phone' => '+2348031234567',
                'code' => '000000',
            ])->assertStatus(422);
        }

        // Even the real code fails once locked after 5 attempts
        $this->postJson('/api/account/whatsapp/verify-otp', [
            'phone' => '+2348031234567',
            'code' => '482910',
        ])->assertStatus(422);

        // Fresh OTP succeeds
        $otp->refresh();
        $otp->update(['attempts' => 0, 'expires_at' => now()->addMinutes(5)]);
        $verify = $this->postJson('/api/account/whatsapp/verify-otp', [
            'phone' => '+2348031234567',
            'code' => '482910',
        ]);
        $verify->assertOk();
        $verify->assertJsonPath('whatsapp_phone', '+2348031234567');

        $this->assertNotNull($user->fresh()->whatsapp_verified_at);

        // Unlink wipes phone & active WhatsApp sessions
        CopilotSession::create([
            'channel' => CopilotSession::CHANNEL_WHATSAPP,
            'channel_identifier' => '+2348031234567:100200300400',
            'phone' => '+2348031234567',
            'user_id' => $user->id,
            'business_id' => $business->id,
            'state' => CopilotSession::STATE_IDLE,
            'context_json' => [],
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->deleteJson('/api/account/whatsapp')->assertNoContent();
        $this->assertNull($user->fresh()->whatsapp_phone);
        $this->assertDatabaseCount('copilot_sessions', 0);
    }

    public function test_unlinked_phone_is_rejected_and_rate_limited(): void
    {
        $this->seedPlatformWhatsApp();
        $this->createStaffWorkspace('owner');

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.REJ_1']]], 200),
        ]);

        // Run jobs inline
        config()->set('queue.default', 'sync');

        foreach (['IN_1', 'IN_2', 'IN_3'] as $idx => $id) {
            $this->dispatchWebhookMessage([
                'id' => "wamid.{$id}",
                'from' => '2348090001111',
                'type' => 'text',
                'text' => ['body' => 'pending'],
            ]);
        }

        // Only 1 polite rejection sent in 24 hours
        Http::assertSentCount(1);
    }

    public function test_whatsapp_copilot_draft_disambiguation_double_tap_lock_and_send(): void
    {
        $this->seedPlatformWhatsApp();
        [$owner, $business] = $this->createStaffWorkspace('owner', [], [
            'whatsapp_phone' => '+2348031234567',
            'whatsapp_verified_at' => now(),
        ]);

        $custCement = Customer::create([
            'business_id' => $business->id,
            'name' => 'Dangote Cement',
            'email' => 'ap@dangotecement.ng',
            'phone' => '+2348032220001',
        ]);
        Customer::create([
            'business_id' => $business->id,
            'name' => 'Dangote Sugar',
            'email' => 'ap@dangotesugar.ng',
            'phone' => '+2348032220002',
        ]);

        $sentPayloads = [];
        Http::fake(function (ClientRequest $req) use (&$sentPayloads) {
            if (str_contains($req->url(), '/messages')) {
                $sentPayloads[] = $req->data();

                return Http::response(['messages' => [['id' => 'wamid.OUT_'.count($sentPayloads)]]], 200);
            }

            return Http::response([], 404);
        });

        config()->set('queue.default', 'sync');

        // Step 1: Ambiguous "Dangote" triggers Interactive List customer picker
        $this->dispatchWebhookMessage([
            'id' => 'wamid.COPILOT_1',
            'from' => '2348031234567',
            'type' => 'text',
            'text' => ['body' => 'Invoice Dangote for 20 bags of cement at 9500, VAT 7.5%, due in 7 days'],
        ]);

        $session = CopilotSession::where('channel', 'whatsapp')->where('user_id', $owner->id)->firstOrFail();
        $this->assertSame(CopilotSession::STATE_AWAITING_CUSTOMER_SELECTION, $session->state);
        $this->assertSame('list', $sentPayloads[0]['interactive']['type'] ?? null);

        // Step 2: Staff selects Dangote Cement from Interactive List
        $this->dispatchWebhookMessage([
            'id' => 'wamid.COPILOT_2',
            'from' => '2348031234567',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list_reply',
                'list_reply' => [
                    'id' => "copilot:select_customer:{$session->uuid}:{$custCement->uuid}",
                    'title' => 'Dangote Cement',
                ],
            ],
        ]);

        $session->refresh();
        $this->assertSame(CopilotSession::STATE_AWAITING_CONFIRMATION, $session->state);
        $this->assertSame('button', $sentPayloads[1]['interactive']['type'] ?? null);

        // Step 3: Tap "Confirm & Send" — second duplicate interactive tap must NOT duplicate invoice
        $confirmBtnId = "copilot:confirm_send:{$session->uuid}";
        $this->dispatchWebhookMessage([
            'id' => 'wamid.COPILOT_3A',
            'from' => '2348031234567',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => $confirmBtnId, 'title' => 'Confirm & Send'],
            ],
        ]);
        $this->dispatchWebhookMessage([
            'id' => 'wamid.COPILOT_3B',
            'from' => '2348031234567',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => $confirmBtnId, 'title' => 'Confirm & Send'],
            ],
        ]);

        $invoices = Invoice::where('business_id', $business->id)->get();
        $this->assertCount(1, $invoices);
        $this->assertSame($custCement->id, $invoices->first()->customer_id);
        $this->assertSame(Invoice::STATUS_SENT, $invoices->first()->status);
    }

    public function test_voice_note_transcription_creates_proforma_and_respects_approval_workflow(): void
    {
        $this->seedPlatformWhatsApp();
        [$owner, $business] = $this->createStaffWorkspace('owner', [], [
            'whatsapp_phone' => '+2348035556666',
            'whatsapp_verified_at' => now(),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Energy Ltd',
            'email' => 'ap@acme.ng',
            'phone' => '+2348031112222',
        ]);

        // Fake Meta media metadata + binary .ogg + outbound messages
        Http::fake([
            'https://graph.facebook.com/v21.0/media-voice-999' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=999',
                'mime_type' => 'audio/ogg; codecs=opus',
                'file_size' => 2048,
            ], 200),
            'https://lookaside.fbsbx.com/*' => Http::response('OggS-fake-voice-bytes', 200, ['Content-Type' => 'audio/ogg']),
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.VOICE_OUT']]], 200),
        ]);

        // Force Gemini audio transcription mock via config or mock AudioTranscriptionService
        $this->mock(AudioTranscriptionService::class, function ($mock): void {
            $mock->shouldReceive('transcribeWhatsAppVoiceNote')
                ->once()
                ->andReturn('Proforma Acme Energy Ltd ₦500k for annual turbine audit');
        });

        config()->set('queue.default', 'sync');

        $this->dispatchWebhookMessage([
            'id' => 'wamid.VOICE_IN_1',
            'from' => '2348035556666',
            'type' => 'audio',
            'audio' => ['id' => 'media-voice-999', 'mime_type' => 'audio/ogg; codecs=opus'],
        ]);

        $session = CopilotSession::where('channel', 'whatsapp')->where('user_id', $owner->id)->firstOrFail();
        $this->assertSame(CopilotSession::STATE_AWAITING_CONFIRMATION, $session->state);
        $this->assertSame(Invoice::DOC_PROFORMA, $session->context_json['draft']['document_type'] ?? null);

        $this->dispatchWebhookMessage([
            'id' => 'wamid.VOICE_CONFIRM',
            'from' => '2348035556666',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => "copilot:save_draft:{$session->uuid}", 'title' => 'Save as Draft'],
            ],
        ]);

        $proforma = Invoice::where('business_id', $business->id)->firstOrFail();
        $this->assertSame(Invoice::DOC_PROFORMA, $proforma->document_type);
        $this->assertSame($customer->id, $proforma->customer_id);
        $this->assertGreaterThan(0, $proforma->net_payable_kobo);
    }

    public function test_rbac_starter_quota_workspace_switch_and_approval_hold_enforced(): void
    {
        $this->seedPlatformWhatsApp();
        [$staff, $biz1, $owner] = $this->createStaffWorkspace('viewer', [
            'name' => 'Alpha Trading Ltd',
            'plan' => 'starter',
        ], [
            'whatsapp_phone' => '+2348037778888',
            'whatsapp_verified_at' => now(),
        ]);

        $staff->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();

        $biz2 = Business::create([
            'owner_id' => $staff->id,
            'name' => 'Beta Advisory Ltd',
            'email' => 'beta@advisory.ng',
            'phone' => '+2348030009999',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        app(RoleService::class)->ensureDefaultRoles($biz2);
        $ownerRole2 = app(RoleService::class)->resolveRole($biz2, 'owner');
        $biz2->users()->attach($staff->id, [
            'role' => 'owner',
            'role_id' => $ownerRole2?->id,
            'status' => 'active',
        ]);

        $betaCustomer = Customer::create([
            'business_id' => $biz2->id,
            'name' => 'Kano Mills',
            'email' => 'finance@kanomills.ng',
            'phone' => '+2348036667777',
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.GEN']]], 200),
        ]);
        config()->set('queue.default', 'sync');

        // Viewer in Alpha Trading cannot create invoices
        $this->dispatchWebhookMessage([
            'id' => 'wamid.RBAC_DENY',
            'from' => '2348037778888',
            'type' => 'text',
            'text' => ['body' => 'Invoice Kano Mills 50k for audit'],
        ]);
        $this->assertSame(0, Invoice::count());

        // Multi-org switch to Beta Advisory (where staff is Owner)
        $this->dispatchWebhookMessage([
            'id' => 'wamid.SW_1',
            'from' => '2348037778888',
            'type' => 'text',
            'text' => ['body' => 'switch'],
        ]);
        $this->dispatchWebhookMessage([
            'id' => 'wamid.SW_2',
            'from' => '2348037778888',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list_reply',
                'list_reply' => ['id' => "copilot:switch_org:{$biz2->uuid}", 'title' => 'Beta Advisory Ltd'],
            ],
        ]);
        $this->assertSame($biz2->id, $staff->fresh()->whatsapp_active_business_id);

        // Configure an Approval Policy on Beta Advisory requiring manager approval above 100k NGN
        $tenancy = app(TenantDatabaseManager::class);
        $tenancy->ensureProvisioned($biz2);
        $tenancy->runForBusiness($biz2, function () use ($owner): void {
            ApprovalPolicy::updateOrCreate(
                ['action_key' => 'invoice.send'],
                [
                    'name' => 'High Value Invoice',
                    'is_active' => true,
                    'min_amount_kobo' => 10_000_000,
                    'stages' => [['order' => 1, 'label' => 'Owner Approval', 'role_slug' => 'owner', 'user_id' => $owner->id]],
                ]
            );
        });

        // Create high-value invoice (₦250,000) & Confirm & Send -> MUST stay draft (approval_required)
        $this->dispatchWebhookMessage([
            'id' => 'wamid.HIGH_1',
            'from' => '2348037778888',
            'type' => 'text',
            'text' => ['body' => 'Invoice Kano Mills 250k for ERP implementation'],
        ]);
        $session = CopilotSession::where('channel', 'whatsapp')
            ->where('user_id', $staff->id)
            ->where('business_id', $biz2->id)
            ->firstOrFail();

        $this->dispatchWebhookMessage([
            'id' => 'wamid.HIGH_2',
            'from' => '2348037778888',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => "copilot:confirm_send:{$session->uuid}", 'title' => 'Confirm & Send'],
            ],
        ]);

        $held = Invoice::where('business_id', $biz2->id)->firstOrFail();
        $this->assertSame($betaCustomer->id, $held->customer_id);
        $this->assertSame(Invoice::STATUS_DRAFT, $held->status);
    }

    public function test_web_app_copilot_uses_identical_core_and_supports_overdue_nudge_and_quote_convert(): void
    {
        Queue::fake();

        [$owner, $business] = $this->createStaffWorkspace('owner');
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Zenith Foods Ltd',
            'email' => 'ap@zenithfoods.ng',
            'phone' => '+2348034445555',
        ]);

        Sanctum::actingAs($owner);

        // 1. Web chat creates invoice via same CopilotOrchestratorService
        $draftRes = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', [
                'text' => 'Invoice Zenith Foods Ltd 120k for cold storage rental',
            ]);

        $draftRes->assertOk();
        $draftRes->assertJsonPath('reply.state', CopilotSession::STATE_AWAITING_CONFIRMATION);
        $sessionUuid = $draftRes->json('reply.session_uuid');

        $confirmRes = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', [
                'action_id' => "copilot:confirm_send:{$sessionUuid}",
            ]);

        $confirmRes->assertOk();
        $confirmRes->assertJsonPath('reply.state', CopilotSession::STATE_IDLE);
        $invUuid = $confirmRes->json('reply.structured_payload.document_uuid');
        $this->assertNotEmpty($invUuid);

        // Mark invoice overdue & test overdue + Nudge via web channel
        $inv = Invoice::where('uuid', $invUuid)->firstOrFail();
        $inv->update([
            'status' => Invoice::STATUS_OVERDUE,
            'due_date' => now()->subDays(5)->toDateString(),
        ]);

        $overdueRes = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', ['text' => 'overdue']);
        $overdueRes->assertOk();
        $overdueRes->assertJsonPath('reply.structured_payload.kind', 'overdue_list');

        $nudgeRes = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', ['action_id' => "copilot:nudge:{$inv->uuid}"]);
        $nudgeRes->assertOk();
        Queue::assertPushed(SendChaserNotificationJob::class, 1);
        $this->assertSame(1, ChaserLog::where('invoice_id', $inv->id)->where('event_type', 'overdue_notice')->count());

        // Create quote via web chat & test quotes + convert to invoice
        $qDraft = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', ['text' => 'Quote Zenith Foods Ltd 80k for maintenance']);
        $qSid = $qDraft->json('reply.session_uuid');

        $qSave = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', ['action_id' => "copilot:save_draft:{$qSid}"]);
        $qUuid = $qSave->json('reply.structured_payload.document_uuid');

        $convertRes = $this->withHeaders(['X-Business-Id' => $business->uuid])
            ->postJson('/api/copilot/message', ['action_id' => "copilot:convert:{$qUuid}"]);
        $convertRes->assertOk();
        $convertedNumber = $convertRes->json('reply.structured_payload.document_number');
        $this->assertStringStartsWith('INV-', (string) $convertedNumber);
    }
}
