<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Assistant\Services\AiComplexityClassifier;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Assistant\Services\CopilotIntentRouter;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class AiTierRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function configureThreeTiers(): void
    {
        config([
            'services.ai.provider' => 'deepseek',
            'services.ai.groq.api_key' => 'gsk-free-secret-key',
            'services.ai.groq.model' => 'llama-3.1-8b-instant',
            'services.ai.deepseek.api_key' => 'sk-low-deepseek-key',
            'services.ai.deepseek.model' => 'deepseek-chat',
            'services.ai.anthropic.api_key' => 'sk-ant-high-secret-key',
            'services.ai.anthropic.model' => 'claude-sonnet-4-6',
            'services.ai.tiers.free' => ['provider' => 'groq', 'model' => 'llama-3.1-8b-instant'],
            'services.ai.tiers.low' => ['provider' => 'deepseek', 'model' => 'deepseek-chat'],
            'services.ai.tiers.high' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-4-6'],
        ]);
    }

    private function createWorkspace(): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'name' => 'Tiered Supply Ltd',
            'email' => 'ops@tiered.ng',
            'owner_id' => $user->id,
            'status' => 'active',
            'plan' => 'enterprise',
        ]);
        app(TenantDatabaseManager::class)->ensureProvisioned($business);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $ownerRole = $roles->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);

        return [$user, $business];
    }

    public function test_three_tier_gateway_routes_by_tier_and_supports_groq_deepseek_anthropic(): void
    {
        $this->configureThreeTiers();

        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['text' => 'Which customer should I bill?'])]]],
                'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 12],
            ], 200),
            'api.deepseek.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['ok' => 'low-tier-draft'])]]],
                'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 45],
            ], 200),
            'api.anthropic.com/v1/messages' => function (Request $req) {
                $this->assertSame('sk-ant-high-secret-key', $req->header('x-api-key')[0] ?? '');
                $this->assertSame('2023-06-01', $req->header('anthropic-version')[0] ?? '');

                return Http::response([
                    'content' => [['type' => 'text', 'text' => json_encode(['answer' => 'Deep cashflow analysis from Frontier tier.'])]],
                    'usage' => ['input_tokens' => 250, 'output_tokens' => 80],
                ], 200);
            },
        ]);

        $ai = app(AiGatewayService::class);

        $freeRes = $ai->generateJson('System', 'Phrase step', ['tier' => AiGatewayService::TIER_FREE]);
        $this->assertNotNull($freeRes);
        $this->assertSame('free', $freeRes['tier']);
        $this->assertSame('groq', $freeRes['provider']);
        $this->assertSame('llama-3.1-8b-instant', $freeRes['model']);
        $this->assertSame(40, $freeRes['usage']['prompt_tokens']);

        $lowRes = $ai->generateJson('System', 'Simple draft', ['tier' => AiGatewayService::TIER_LOW]);
        $this->assertNotNull($lowRes);
        $this->assertSame('low', $lowRes['tier']);
        $this->assertSame('deepseek', $lowRes['provider']);

        $highRes = $ai->generateJson('System', 'Complex audit', ['tier' => AiGatewayService::TIER_HIGH]);
        $this->assertNotNull($highRes);
        $this->assertSame('high', $highRes['tier']);
        $this->assertSame('anthropic', $highRes['provider']);
        $this->assertSame('claude-sonnet-4-6', $highRes['model']);
        $this->assertSame(250, $highRes['usage']['prompt_tokens']);
        $this->assertSame(80, $highRes['usage']['completion_tokens']);
    }

    public function test_free_tier_rate_limit_and_low_confidence_escalate_automatically_to_low_tier(): void
    {
        $this->configureThreeTiers();

        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'Rate limited']], 429)
                ->push([
                    'choices' => [['message' => ['content' => json_encode(['skill' => 'invoicing', 'confidence' => 0.35, 'alternatives' => ['workspace_assistant']])]]],
                ], 200),
            'api.deepseek.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [['message' => ['content' => json_encode(['escalated' => true])]]],
                    'usage' => ['prompt_tokens' => 55, 'completion_tokens' => 10],
                ], 200)
                ->push([
                    'choices' => [['message' => ['content' => json_encode(['skill' => 'workspace_assistant', 'confidence' => 0.94])]]],
                ], 200),
        ]);

        $ai = app(AiGatewayService::class);

        // 1. Free HTTP 429 automatically escalates to Low tier
        $res = $ai->generateJson('System', 'Need answer', ['tier' => AiGatewayService::TIER_FREE]);
        $this->assertNotNull($res);
        $this->assertSame('low', $res['tier']);
        $this->assertSame('deepseek', $res['provider']);
        $this->assertTrue((bool) ($res['data']['escalated'] ?? false));

        // 2. Low routing confidence on Free tier automatically escalates to Low tier
        $router = app(CopilotIntentRouter::class);
        $routed = $router->routeWithDetails('Need help with something vague', app(CopilotSkillRegistry::class));
        $this->assertFalse($routed['ambiguous']);
        $this->assertSame('workspace_assistant', $routed['skill']?->key());
        $this->assertSame(0.94, $routed['confidence']);
    }

    public function test_complexity_classifier_and_deterministic_continuation_save_llm_calls(): void
    {
        $this->configureThreeTiers();

        $classifier = app(AiComplexityClassifier::class);
        $this->assertTrue($classifier->isObviousContinuation('+2348031234567'));
        $this->assertTrue($classifier->isObviousContinuation('1'));
        $this->assertFalse($classifier->isObviousContinuation('How much have I made this month?'));

        $this->assertSame('low', $classifier->classifyDraft('Invoice Zenith Foods 10 bags of rice at 25000'));
        $this->assertSame(
            'high',
            $classifier->classifyDraft('Invoice Zenith Foods 10 bags at 25000, 5 cartons oil at 18500, 3 drums diesel at 90000, 2 generators at 450000 with 7.5% VAT, 5% WHT, and 10% discount')
        );

        $this->assertSame('low', $classifier->classifyWorkspaceQa('Where do I change my bank details?', 0));
        $this->assertSame('high', $classifier->classifyWorkspaceQa('Compare Nigerian FIRS VAT and WHT obligations vs CIT for an enterprise distributor', 0));

        // Verify guided phone-number continuation skips LLM completely when customer contact is pending
        [$user, $business] = $this->createWorkspace();
        Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Client',
            'phone' => '+2348030000001',
        ]);
        Sanctum::actingAs($user);

        Http::fake([
            'api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['text' => 'What phone number?'])]]]], 200),
            'api.deepseek.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'customer_id' => null,
                    'suggested_customer_name' => 'Unknown Client Co',
                    'document_type' => 'invoice',
                    'vat_rate' => 7.5,
                    'wht_rate' => 0,
                    'items' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price_kobo' => 5000000, 'tax_treatment' => 'taxable']],
                ])]]],
            ], 200),
        ]);

        // Turn 1: draft for unknown customer hits low tier for extraction & free tier for phrasing
        $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => 'Invoice Unknown Client Co 50,000 for consulting'])
            ->assertOk();

        // Reset HTTP recorder before Turn 2 phone-number reply
        Http::fake();
        $step2 = $this->withHeader('X-Organization-Id', $business->uuid)
            ->postJson('/api/copilot/message', ['text' => '+2348039991122'])
            ->assertOk();

        // No LLM calls should have been made on Turn 2 phone-number continuation
        Http::assertNothingSent();
        $this->assertSame('awaiting_confirmation', $step2->json('reply.state'));
    }
}
