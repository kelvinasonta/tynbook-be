<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class CopilotSkillRouterTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthenticatedWorkspace(): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Atlas Ops Ltd',
            'email' => 'ops@atlas.ng',
            'phone' => '+2348035550000',
            'plan' => 'growth',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $role = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $role?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id, 'plan' => 'growth']);

        return [$owner, $business];
    }

    private function registerDummyProjectsSkill(): void
    {
        $skill = new class implements CopilotSkill
        {
            public function key(): string
            {
                return 'projects';
            }

            public function requiredModule(): ?string
            {
                return null;
            }

            public function label(): string
            {
                return 'Projects & Tasks';
            }

            public function intentDescription(): string
            {
                return 'Create project tasks, log project hours, or check milestone progress.';
            }

            public function commands(): array
            {
                return ['tasks', 'projects'];
            }

            public function actionPrefixes(): array
            {
                return ['copilot:projects:'];
            }

            public function menuButtons(CopilotContext $ctx): array
            {
                return [['id' => 'copilot:menu:tasks', 'title' => 'Open Tasks']];
            }

            public function promptExamples(CopilotContext $ctx): array
            {
                return ['"Add task Review Q4 budget to HQ Fitout"'];
            }

            public function keywordScore(string $prompt): int
            {
                $lower = strtolower($prompt);

                return (str_contains($lower, 'task') || str_contains($lower, 'project') || str_contains($lower, 'milestone'))
                    ? 80
                    : 0;
            }

            public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
            {
                return new CopilotReply(
                    text: "Open tasks for {$ctx->business->name}: 3 active.",
                    buttons: [['id' => 'copilot:projects:complete:42', 'title' => 'Complete Task #42']],
                );
            }

            public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
            {
                $taskId = substr($actionId, strlen('copilot:projects:complete:'));

                return new CopilotReply("Marked project task #{$taskId} as done.");
            }

            public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
            {
                return new CopilotReply("Project task saved with assignee: {$text}.");
            }

            public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
            {
                return new CopilotReply(
                    text: "Who should I assign this project task to? ({$prompt})",
                    state: 'awaiting_project_assignee',
                    intent: 'projects_assign',
                    context: ['draft_task' => $prompt],
                    persistActiveSkill: true,
                );
            }
        };

        app(CopilotSkillRegistry::class)->register($skill);
    }

    public function test_invoicing_skill_auto_registers_and_external_module_skill_routes_without_core_changes(): void
    {
        $registry = app(CopilotSkillRegistry::class);
        $this->assertNotNull($registry->find('invoicing'));

        $this->registerDummyProjectsSkill();

        [$owner, $business] = $this->createAuthenticatedWorkspace();
        Sanctum::actingAs($owner);

        $headers = ['X-Business-Id' => (string) $business->id];

        // 1. Registered command routes to dummy Projects skill
        $cmdRes = $this->postJson('/api/copilot/message', ['text' => 'tasks'], $headers)->assertOk();
        $this->assertStringContainsString('Open tasks for Atlas Ops Ltd: 3 active.', (string) $cmdRes->json('reply.text'));

        // 2. Skill action prefix routes back to dummy Projects skill
        $actionRes = $this->postJson('/api/copilot/message', ['action_id' => 'copilot:projects:complete:42'], $headers)->assertOk();
        $this->assertStringContainsString('Marked project task #42 as done.', (string) $actionRes->json('reply.text'));

        // 3. Offline keyword routing sends project prompt to Projects skill & multi-turn continuation stays with Projects skill
        config()->set('services.ai.gemini.api_key', '');
        config()->set('services.ai.openai.api_key', '');

        $promptRes = $this->postJson('/api/copilot/message', ['text' => 'Create a project task for office cabling'], $headers)->assertOk();
        $this->assertSame('awaiting_project_assignee', $promptRes->json('reply.state'));
        $this->assertStringContainsString('Who should I assign this project task to?', (string) $promptRes->json('reply.text'));

        $followUpRes = $this->postJson('/api/copilot/message', ['text' => 'Chinedu'], $headers)->assertOk();
        $this->assertSame('idle', $followUpRes->json('reply.state'));
        $this->assertStringContainsString('Project task saved with assignee: Chinedu.', (string) $followUpRes->json('reply.text'));

        // 4. Menu enforces <= 3 interactive buttons even with multiple skills registered
        $menuRes = $this->postJson('/api/copilot/message', ['text' => 'menu'], $headers)->assertOk();
        $this->assertLessThanOrEqual(3, count($menuRes->json('reply.buttons') ?? []));
    }

    public function test_llm_intent_router_selects_registered_skill_when_ai_key_is_configured(): void
    {
        $this->registerDummyProjectsSkill();

        [$owner, $business] = $this->createAuthenticatedWorkspace();
        Sanctum::actingAs($owner);

        config()->set('services.ai.provider', 'gemini');
        config()->set('services.ai.gemini.api_key', 'fake-gemini-key');
        config()->set('services.ai.gemini.model', 'gemini-2.5-flash');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode(['skill' => 'projects', 'confidence' => 0.96]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        // Even without obvious keywords, LLM intent classifier routes to 'projects'
        $res = $this->postJson(
            '/api/copilot/message',
            ['text' => 'Follow up with Ada on Friday deliverable'],
            ['X-Business-Id' => (string) $business->id]
        )->assertOk();

        $this->assertSame('awaiting_project_assignee', $res->json('reply.state'));
        $this->assertStringContainsString('Who should I assign this project task to?', (string) $res->json('reply.text'));
    }

    public function test_workspace_assistant_answers_revenue_navigation_support_and_records_human_button_labels(): void
    {
        [$owner, $business] = $this->createAuthenticatedWorkspace();
        Sanctum::actingAs($owner);

        config()->set('services.ai.gemini.api_key', '');
        config()->set('services.ai.openai.api_key', '');

        $headers = ['X-Business-Id' => (string) $business->id];

        // 1. "How much have I made?" answers revenue summary instead of asking for a customer phone number
        $revRes = $this->postJson('/api/copilot/message', ['text' => 'How much have I made?'], $headers)->assertOk();
        $this->assertStringContainsString('Collected this month:', (string) $revRes->json('reply.text'));
        $this->assertStringNotContainsString('Reply with their phone number', (string) $revRes->json('reply.text'));

        // 2. "Where can I..." navigation returns direct workspace route links
        $navRes = $this->postJson('/api/copilot/message', ['text' => 'Where can I update my bank account?'], $headers)->assertOk();
        $this->assertStringContainsString('Organization Settings', (string) $navRes->json('reply.text'));
        $this->assertSame("/org/{$business->uuid}/settings", $navRes->json('reply.structured_payload.nav_links.0.url'));

        // 3. Support handoff provision
        $supRes = $this->postJson('/api/copilot/message', ['text' => 'I want to talk to a human agent'], $headers)->assertOk();
        $this->assertTrue((bool) $supRes->json('reply.structured_payload.handoff.ready'));
        $this->assertSame("/org/{$business->uuid}/support", $supRes->json('reply.structured_payload.handoff.support_url'));

        // 4. Button actions store human label, NEVER raw "copilot:cancel:..." IDs
        $sessionUuid = (string) $supRes->json('thread.session_uuid');
        $cancelRes = $this->postJson('/api/copilot/message', ['action_id' => "copilot:cancel:{$sessionUuid}"], $headers)->assertOk();
        $messages = $cancelRes->json('thread.messages') ?? [];
        $userMessages = array_values(array_filter($messages, fn (array $m) => ($m['role'] ?? '') === 'user'));
        $lastUserContent = (string) ($userMessages[count($userMessages) - 1]['content'] ?? '');
        $this->assertSame('Cancel', $lastUserContent);
        $this->assertStringNotContainsString('copilot:cancel:', $lastUserContent);

        // 5. AI assistant name is configurable via AI_ASSISTANT_NAME / services.ai.assistant_name
        config()->set('services.ai.assistant_name', 'Judith');
        $sessionRes = $this->getJson('/api/copilot/session', $headers)->assertOk();
        $this->assertSame('Judith', $sessionRes->json('assistant_name'));
    }

    public function test_deepseek_provider_routes_text_and_ogg_asr_with_zero_tools_and_zero_pii(): void
    {
        [$owner, $business] = $this->createAuthenticatedWorkspace();
        $business->update([
            'account_number' => '0123456789',
            'paystack_secret_key' => 'sk_live_secret_do_not_leak',
        ]);
        $customer = \Modules\Customers\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Zenith Foods Ltd',
            'email' => 'secret-billing@zenith.ng',
            'phone' => '+2348099988877',
        ]);

        Sanctum::actingAs($owner);

        config()->set('services.ai.provider', 'deepseek');
        config()->set('services.ai.deepseek.api_key', 'sk-deepseek-test-key');
        config()->set('services.ai.deepseek.model', 'deepseek-chat');
        config()->set('services.ai.gemini.api_key', '');
        config()->set('services.ai.openai.api_key', '');

        Http::fake([
            'api.deepseek.com/v1/tools/asr' => Http::response([
                'request_id' => 'asr-1',
                'text' => 'Invoice Zenith Foods Ltd for 5 bags of rice at 75000',
            ], 200),
            'api.deepseek.com/v1/chat/completions' => function (\Illuminate\Http\Client\Request $req) use ($customer) {
                $body = json_encode($req->data());
                // Strict security boundary: no tools, no customer PII, no bank/API secrets sent to DeepSeek
                $this->assertArrayNotHasKey('tools', $req->data());
                $this->assertStringNotContainsString('secret-billing@zenith.ng', (string) $body);
                $this->assertStringNotContainsString('+2348099988877', (string) $body);
                $this->assertStringNotContainsString('0123456789', (string) $body);
                $this->assertStringNotContainsString('sk_live_secret_do_not_leak', (string) $body);

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'customer_id' => $customer->id,
                                'suggested_customer_name' => null,
                                'document_type' => 'invoice',
                                'issue_date' => now()->toDateString(),
                                'due_date' => now()->addDays(14)->toDateString(),
                                'vat_rate' => 7.5,
                                'wht_rate' => 0,
                                'items' => [[
                                    'description' => 'Bags of rice',
                                    'quantity' => 5,
                                    'unit_price_kobo' => 7500000,
                                    'tax_treatment' => 'taxable',
                                ]],
                            ]),
                        ],
                    ]],
                ], 200);
            },
        ]);

        // 1. Test DeepSeek ASR (.ogg voice note)
        $aiGateway = app(\Modules\Assistant\Services\AiGatewayService::class);
        $this->assertSame('deepseek', $aiGateway->configuredProvider());
        $transcript = $aiGateway->transcribeAudio('fake-ogg-opus-bytes', 'audio/ogg');
        $this->assertSame('Invoice Zenith Foods Ltd for 5 bags of rice at 75000', $transcript);

        // 2. Test DeepSeek Invoice AI drafting via Copilot
        $res = $this->postJson(
            '/api/copilot/message',
            ['text' => $transcript],
            ['X-Business-Id' => (string) $business->id]
        )->assertOk();

        $this->assertSame('awaiting_confirmation', $res->json('reply.state'));
        $this->assertSame('draft_preview', $res->json('reply.structured_payload.kind'));
    }
}
