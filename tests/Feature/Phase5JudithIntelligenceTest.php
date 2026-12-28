<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Assistant\Data\CopilotInputData;
use Modules\Assistant\Models\AssistantWorkspaceMemory;
use Modules\Assistant\Models\CopilotSession;
use Modules\Assistant\Services\CopilotOrchestratorService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class Phase5JudithIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspace(): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Judith Test Co',
            'slug' => 'judith-test-co',
            'currency' => 'NGN',
            'plan' => 'business',
            'status' => 'active',
        ]);
        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $roles->resolveRole($business, 'owner')?->id,
        ]);

        app(TenantDatabaseManager::class)->ensureProvisioned($business);

        return [$owner, $business];
    }

    public function test_low_confidence_llm_routing_returns_clarification_with_two_candidates(): void
    {
        [$owner, $business] = $this->createWorkspace();

        config([
            'services.ai.provider' => 'gemini',
            'services.ai.gemini_api_key' => 'test-gemini-key',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'skill' => 'invoicing',
                                'confidence' => 0.42,
                                'alternatives' => ['finance'],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $orchestrator = app(CopilotOrchestratorService::class);
        $response = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$owner->id}:biz:{$business->id}",
            user: $owner,
            business: $business,
            text: 'Sort out that pending item from last Tuesday',
        ));

        $this->assertStringContainsString('did you mean', strtolower($response->text));
        $this->assertCount(2, $response->buttons);
        $this->assertStringStartsWith('copilot:clarify:', $response->buttons[0]['id']);
    }

    public function test_compound_read_only_request_executes_multi_step_chain_and_persists_preferences(): void
    {
        [$owner, $business] = $this->createWorkspace();

        config(['services.ai.provider' => 'local']);

        $orchestrator = app(CopilotOrchestratorService::class);

        // Persist workspace preference outside 15-minute session TTL
        $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$owner->id}:biz:{$business->id}",
            user: $owner,
            business: $business,
            text: 'use formal tone',
        ));

        $pref = app(TenantDatabaseManager::class)->runForBusiness($business, function (): ?AssistantWorkspaceMemory {
            return AssistantWorkspaceMemory::where('key', 'workspace_preferences')->first();
        });
        $this->assertSame('formal', $pref?->value['tone'] ?? null);

        // Compound request separated by "and also"
        $response = $orchestrator->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$owner->id}:biz:{$business->id}",
            user: $owner,
            business: $business,
            text: 'how many staff do i have and also show my open vendor bills',
        ));

        $this->assertSame(CopilotSession::STATE_IDLE, $response->state);
        $this->assertNotEmpty($response->text);
    }
}
