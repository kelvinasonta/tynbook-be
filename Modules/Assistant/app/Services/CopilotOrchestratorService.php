<?php

namespace Modules\Assistant\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Assistant\Data\CopilotInputData;
use Modules\Assistant\Data\CopilotResponseData;
use Modules\Assistant\Data\CopilotWebMessageData;
use Modules\Assistant\Models\AssistantWorkspaceMemory;
use Modules\Assistant\Models\CopilotMessage;
use Modules\Assistant\Models\CopilotSession;
use Modules\Shared\Contracts\CopilotOrchestratorContract;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Assistant\Services\CopilotIntentRouter;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;

class CopilotOrchestratorService implements CopilotOrchestratorContract
{
    public const SESSION_TTL_MINUTES = 15;

    private const MAX_CHAIN_STEPS = 4;

    public function __construct(
        private readonly CopilotSkillRegistry $registry,
        private readonly CopilotIntentRouter $router,
        private readonly RoleService $roles,
        private readonly TenantDatabaseManager $tenancy,
        private readonly LedgerIntelligenceService $ledgerIntelligence,
        private readonly ?AiGatewayService $ai = null,
        private readonly ?CopilotReadToolRegistry $readTools = null,
        private readonly ?WorkspaceAdvisoryToolService $advisoryTools = null,
        private readonly ?CopilotAttachmentService $attachments = null,
    ) {}

    public function handleText(
        Business $business,
        User $user,
        string $text,
        string $channel = 'whatsapp',
        ?string $sessionUuid = null,
        ?string $ipAddress = null,
        ?string $channelIdentifier = null,
        ?string $actionId = null,
        ?string $phone = null,
        ?string $phoneNumberId = null,
        string $sourceType = 'text',
    ): array {
        $response = $this->handle(new CopilotInputData(
            channel: $channel,
            channelIdentifier: $channelIdentifier ?? ($phone ?: (string) $user->id),
            user: $user,
            business: $business,
            text: $text !== '' ? $text : null,
            actionId: $actionId,
            phone: $phone,
            phoneNumberId: $phoneNumberId,
            ipAddress: $ipAddress,
            sourceType: $sourceType,
        ));

        return [
            'text' => $response->text,
            'buttons' => $response->buttons,
            'list_items' => $response->listItems,
            'list_title' => $response->listTitle,
            'header' => $response->header,
            'footer' => $response->footer,
            'structured_payload' => $response->structuredPayload,
            'session_uuid' => $response->sessionUuid,
            'skill_used' => $response->state,
        ];
    }

    public function handle(CopilotInputData $input): CopilotResponseData
    {
        $session = $this->resolveSession($input);
        $user = $input->user;
        $business = $input->business;

        $displayInbound = trim((string) ($input->text ?: $input->actionLabel ?: $this->humanizeActionId($input->actionId)));
        if ($displayInbound !== '') {
            $this->recordMessage($session, $business, $user, $input->channel, 'user', $displayInbound);
        }

        if ($guardError = $this->checkWorkspaceAndMembership($user, $business)) {
            return $this->respond($session, $business, $user, $input->channel, CopilotSession::STATE_IDLE, null, [], $guardError);
        }

        $this->tenancy->ensureProvisioned($business);

        $permissions = $this->roles->effectivePermissions($business, $user);
        $ctx = $this->buildContext($input, $session, $permissions);

        $actionId = trim((string) ($input->actionId ?? ''));
        if ($actionId !== '') {
            return $this->handleAction($ctx, $session, $actionId);
        }

        $text = trim((string) ($input->text ?? ''));
        if ($text === '') {
            return $this->handleMenu($session, $ctx);
        }

        $normalizedCmd = strtolower(preg_replace('/\s+/', ' ', $text) ?? $text);

        if (in_array($normalizedCmd, ['cancel', 'stop', 'reset', 'discard', 'abort', 'never mind', 'nevermind', 'forget it', 'start over', 'new chat', 'clear'], true)) {
            return $this->respond(
                $session,
                $business,
                $user,
                $input->channel,
                CopilotSession::STATE_IDLE,
                null,
                [],
                "Draft discarded. Send a command (`menu`, `pending`, `overdue`, `paid`, `quotes`, `switch`) or describe what you want to create.",
            );
        }

        if (in_array($normalizedCmd, ['menu', 'help', 'hi', 'hello', 'start', '?'], true)) {
            return $this->handleMenu($session, $ctx);
        }

        if (in_array($normalizedCmd, ['switch', 'org', 'workspace', 'workspaces'], true)) {
            return $this->handleSwitchPrompt($session, $business, $user, $input->channel);
        }

        $commandSkill = $this->registry->matchCommandFor($normalizedCmd, $ctx);
        if ($commandSkill !== null) {
            $reply = $commandSkill->handleCommand($normalizedCmd, $ctx);
            if ($reply !== null) {
                return $this->applyReply($session, $ctx, $reply, $commandSkill->key());
            }
        }

        if ($session->state === CopilotSession::STATE_AWAITING_ORG_SWITCH) {
            return $this->handleTypedOrgSwitch($session, $business, $user, $input->channel, $text);
        }

        $this->maybeCaptureWorkspacePreference($business, $text, $user->id);

        // Route multi-turn follow-up replies to the skill that owns the pending state,
        // unless the user clearly pivoted to a new question or another module's intent.
        if ($session->state !== CopilotSession::STATE_IDLE && $ctx->activeSkill !== null) {
            if (! $this->isNewQuestionOrIntentShift($text, $ctx->activeSkill, $ctx->recentHistory, $ctx)) {
                $activeSkill = $this->registry->findFor($ctx->activeSkill, $ctx);
                if ($activeSkill !== null) {
                    $reply = $activeSkill->handleContinuation($text, $ctx);
                    if ($reply !== null) {
                        return $this->applyReply($session, $ctx, $reply, $activeSkill->key());
                    }
                }
            }
        }

        // Bounded advisory tool-calling loop (max 4 steps, strictly read-only & RBAC-enforced)
        if ($advisory = $this->tryAdvisoryToolLoop($text, $ctx, $session)) {
            return $advisory;
        }

        // Bounded multi-step tool/skill chaining for compound requests (read-only steps auto-execute;
        // write/confirmation steps stop immediately and ask for explicit user confirmation).
        if ($chained = $this->tryCompoundSkillChain($text, $ctx, $session)) {
            return $chained;
        }

        // Route new free-text/voice prompts via the modular AI Intent Router
        $routeResult = $this->router->routeWithDetails($text, $this->registry, $ctx->recentHistory, $ctx);
        if ($routeResult['ambiguous'] && count($routeResult['candidates']) >= 2) {
            $c1 = $routeResult['candidates'][0];
            $c2 = $routeResult['candidates'][1];

            return $this->respond(
                session: $session,
                business: $business,
                user: $user,
                channel: $input->channel,
                state: CopilotSession::STATE_IDLE,
                intent: null,
                context: [],
                text: "I want to make sure I route this right — did you mean *{$c1->label()}* or *{$c2->label()}*?",
                buttons: [
                    ['id' => 'copilot:clarify:'.$c1->key().':'.rawurlencode(mb_substr($text, 0, 120)), 'title' => $c1->label()],
                    ['id' => 'copilot:clarify:'.$c2->key().':'.rawurlencode(mb_substr($text, 0, 120)), 'title' => $c2->label()],
                ],
            );
        }

        $targetSkill = $routeResult['skill'];
        if ($targetSkill !== null) {
            $reply = $targetSkill->handlePrompt($text, $ctx);
            if ($reply !== null) {
                return $this->applyReply($session, $ctx, $reply, $targetSkill->key());
            }
        }

        return $this->handleMenu($session, $ctx);
    }

    /**
     * Handle a web app inbound message including optional audio/document pre-processing.
     *
     * @return array{reply: array<string, mixed>, thread: array<string, mixed>}
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function processWebMessage(User $user, Business $business, CopilotWebMessageData $data): array
    {
        $attachments = $this->attachments ?? app(CopilotAttachmentService::class);

        $text = $data->text;
        $sourceType = 'text';

        if ($data->hasAudio) {
            $sourceType = 'voice';
            $text = $attachments->transcribeAudio($data->audioBytes, $data->audioMime);
        }

        if ($data->hasDocument) {
            $text = $attachments->extractDocumentPrompt(
                $business,
                $user,
                $data->documentBytes,
                $data->documentMime,
                $text,
            );
            $sourceType = 'document';
        }

        if (($text === null || $text === '') && ($data->actionId === null || $data->actionId === '')) {
            throw new InvalidArgumentException('Enter a message, select an action, or record audio.');
        }

        $response = $this->handle(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$user->id}:biz:{$business->id}",
            user: $user,
            business: $business,
            text: $text,
            actionId: $data->actionId,
            ipAddress: $data->ipAddress,
            sourceType: $sourceType,
            actionLabel: $data->actionLabel,
            currentPage: $data->currentPage,
        ));

        return [
            'reply' => $response->toArray(),
            'thread' => $this->getWebThread($user, $business),
        ];
    }

    /**
     * Load current session history for the Web App Assistant UI.
     *
     * @return array{session_uuid: string, state: string, business_name: string, messages: list<array<string, mixed>>}
     */
    public function getWebThread(User $user, Business $business): array
    {
        $session = $this->resolveSession(new CopilotInputData(
            channel: CopilotSession::CHANNEL_WEB,
            channelIdentifier: "user:{$user->id}:biz:{$business->id}",
            user: $user,
            business: $business,
        ));

        $messages = $session->messages()
            ->where('business_id', $business->id)
            ->latest('id')
            ->limit(40)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (CopilotMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'channel' => $m->channel,
                'content' => $m->content,
                'structured_payload' => $m->structured_payload,
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $permissions = $this->roles->effectivePermissions($business, $user);

        return [
            'session_uuid' => $session->uuid,
            'state' => $session->state,
            'business_name' => $business->name,
            'assistant_name' => $this->assistantName(),
            'permissions' => $permissions,
            'enabled_modules' => $this->activeModulesFor($business),
            'proactive_insights' => $this->ledgerIntelligence->getProactiveInsights($business, $permissions),
            'messages' => $messages,
        ];
    }

    public function resetWebThread(User $user, Business $business): void
    {
        $sessions = CopilotSession::where('channel', CopilotSession::CHANNEL_WEB)
            ->whereIn('channel_identifier', ["user:{$user->id}:biz:{$business->id}", "user:{$user->id}"])
            ->where('business_id', $business->id)
            ->where('actor_type', CopilotSession::ACTOR_STAFF)
            ->get();

        foreach ($sessions as $session) {
            // Preserve chat history rows for compliance & security audit trails instead of hard-deleting.
            $session->update([
                'channel_identifier' => 'archived:'.$session->uuid,
                'state' => CopilotSession::STATE_IDLE,
                'intent' => null,
                'context_json' => [],
                'business_id' => $business->id,
                'expires_at' => now()->subSecond(),
            ]);
        }
    }

    private function resolveSession(CopilotInputData $input): CopilotSession
    {
        $session = CopilotSession::firstOrNew([
            'channel' => $input->channel,
            'channel_identifier' => $input->channelIdentifier,
            'actor_type' => CopilotSession::ACTOR_STAFF,
            'business_id' => $input->business->id,
        ]);

        if (! $session->exists || $session->isExpired()) {
            $session->fill([
                'phone' => $input->phone,
                'phone_number_id' => $input->phoneNumberId,
                'user_id' => $input->user->id,
                'business_id' => $input->business->id,
                'state' => CopilotSession::STATE_IDLE,
                'intent' => null,
                'context_json' => [],
            ]);
        }

        $session->phone = $input->phone ?? $session->phone;
        $session->phone_number_id = $input->phoneNumberId ?? $session->phone_number_id;
        $session->user_id = $input->user->id;
        $session->business_id = $input->business->id;
        $session->expires_at = now()->addMinutes(self::SESSION_TTL_MINUTES);
        $session->save();

        return $session;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function buildContext(CopilotInputData $input, CopilotSession $session, array $permissions): CopilotContext
    {
        $rawContext = is_array($session->context_json) ? $session->context_json : [];
        $activeSkill = is_string($rawContext['_active_skill'] ?? null)
            ? $rawContext['_active_skill']
            : null;

        $recentHistory = $session->exists
            ? $session->messages()
                ->where('business_id', $input->business->id)
                ->latest('id')
                ->limit(11)
                ->get(['role', 'content'])
                ->reverse()
                ->slice(0, 10)
                ->map(fn (CopilotMessage $m) => [
                    'role' => (string) $m->role,
                    'content' => mb_substr((string) $m->content, 0, 400),
                ])
                ->values()
                ->all()
            : [];

        $rawContext['_workspace_preferences'] = $this->loadWorkspacePreferences($input->business);
        if ($session->state !== CopilotSession::STATE_IDLE) {
            $rawContext['_draft_summary'] = $this->summarizeDraftState((string) $session->state, $rawContext);
        }

        $rawFeatures = config('features', []);
        $enabledFeatures = [];
        if (is_array($rawFeatures)) {
            foreach ($rawFeatures as $k => $v) {
                $enabledFeatures[(string) $k] = (bool) $v;
            }
        }

        return new CopilotContext(
            user: $input->user,
            business: $input->business,
            channel: $input->channel,
            sessionUuid: $session->uuid,
            sessionState: (string) $session->state,
            sessionIntent: $session->intent,
            contextJson: $rawContext,
            permissions: $permissions,
            sourceType: $input->sourceType,
            ipAddress: $input->ipAddress,
            activeSkill: $activeSkill,
            recentHistory: $recentHistory,
            currentPage: $input->currentPage,
            enabledFeatures: $enabledFeatures,
            enabledModules: $this->activeModulesFor($input->business),
        );
    }

    /**
     * @return list<string>
     */
    private function activeModulesFor(Business $business): array
    {
        $enabledModules = app(ModuleManager::class)->enabledFor($business);
        $rawFeatures = config('features', []);
        $features = is_array($rawFeatures) ? $rawFeatures : [];

        $active = [];
        foreach ($enabledModules as $mod) {
            $featureKey = match ($mod) {
                'sales_orders' => 'crm',
                'communications' => 'notifications',
                default => $mod,
            };
            if (array_key_exists($featureKey, $features) && ! $features[$featureKey]) {
                continue;
            }
            if (array_key_exists($mod, $features) && ! $features[$mod]) {
                continue;
            }
            $active[] = $mod;
        }

        foreach ($features as $key => $enabled) {
            $strKey = (string) $key;
            if (! $enabled || str_starts_with($strKey, 'auth_') || $strKey === 'copilot') {
                continue;
            }
            if (array_key_exists($strKey, config('modules.modules', []))) {
                continue;
            }
            $active[] = $strKey;
        }

        return array_values(array_unique($active));
    }

    /**
     * Prevent a pending multi-step draft from trapping unrelated questions like "How much have I made?".
     *
     * @param  list<array{role: string, content: string}>  $recentHistory
     */
    private function tryAdvisoryToolLoop(string $text, CopilotContext $ctx, CopilotSession $session): ?CopilotResponseData
    {
        $executor = $this->advisoryTools ?? app(WorkspaceAdvisoryToolService::class);
        $registry = $this->readTools ?? app(CopilotReadToolRegistry::class);

        $plannedTools = array_values(array_filter(
            $this->detectAdvisoryTools($text),
            function (string $toolName) use ($registry, $ctx): bool {
                $tool = $registry->find($toolName);
                if ($tool === null) {
                    return false;
                }
                $module = $tool->requiredModule();

                return $module === null || $ctx->isModuleEnabled($module);
            },
        ));
        if ($plannedTools === []) {
            return null;
        }

        $ai = $this->ai ?? (app()->bound(AiGatewayService::class) ? app(AiGatewayService::class) : null);

        $toolResults = [];
        $forbiddenTools = [];

        if ($ai !== null && $ai->hasExternalProvider()) {
            $authorizedTools = $registry->authorizedFor($ctx);
            $toolSpecs = array_map(
                fn ($t): string => "- {$t->name()}: {$t->description()}",
                $authorizedTools,
            );

            for ($step = 0; $step < self::MAX_CHAIN_STEPS; $step++) {
                $resultsBlock = $toolResults === []
                    ? 'None yet.'
                    : (json_encode($toolResults, JSON_UNESCAPED_SLASHES) ?: '{}');

                $brandName = PlatformBrand::name();
                $system = "You are Judith, {$brandName}'s workspace-mastering AI advisor.\n"
                    ."Authorized read-only tools for this user:\n".($toolSpecs !== [] ? implode("\n", $toolSpecs) : '- none')."\n"
                    ."Tool outputs gathered so far:\n{$resultsBlock}\n\n"
                    ."Rules:\n"
                    ."- Never invent or calculate financial figures; cite numbers verbatim from tool outputs.\n"
                    ."- Never attempt writes without explicit user confirmation.\n"
                    ."- Return ONLY JSON: {\"action\":\"call_tool\",\"tool\":\"<name>\",\"args\":{}} OR {\"action\":\"final_answer\",\"answer\":\"<concise markdown citing exact facts>\"}.";

                $advisoryTier = app(AiComplexityClassifier::class)->classifyAdvisory($text);
                $res = $ai->generateJson($system, $text, ['tier' => $advisoryTier]);
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                $action = (string) ($data['action'] ?? '');

                if ($action === 'final_answer' && ! empty($data['answer'])) {
                    return $this->respond(
                        session: $session,
                        business: $ctx->business,
                        user: $ctx->user,
                        channel: $ctx->channel,
                        state: CopilotSession::STATE_IDLE,
                        intent: 'advisory',
                        context: ['_active_skill' => 'advisory'],
                        text: trim((string) $data['answer']),
                        structured: ['kind' => 'advisory', 'tools_used' => array_keys($toolResults)],
                    );
                }

                if ($action === 'call_tool' && ! empty($data['tool'])) {
                    $toolName = (string) $data['tool'];
                    $args = is_array($data['args'] ?? null) ? $data['args'] : [];
                    $out = $executor->executeTool($ctx, $toolName, $args);
                    if ($out['ok']) {
                        $toolResults[$toolName] = $out['data'] ?? [];
                    } elseif (($out['reason'] ?? null) === 'forbidden') {
                        $forbiddenTools[$toolName] = $out['error'] ?? 'Unavailable';
                    }
                    continue;
                }

                break;
            }
        }

        // Deterministic advisory execution (local mode or LLM fallback)
        if ($toolResults === [] && $forbiddenTools === []) {
            foreach (array_slice($plannedTools, 0, self::MAX_CHAIN_STEPS) as $toolName) {
                $out = $executor->executeTool($ctx, $toolName, []);
                if ($out['ok']) {
                    $toolResults[$toolName] = $out['data'] ?? [];
                } elseif (($out['reason'] ?? null) === 'forbidden') {
                    $forbiddenTools[$toolName] = $out['error'] ?? 'Unavailable';
                }
            }
        }

        if ($toolResults === [] && $forbiddenTools !== []) {
            return $this->respond(
                session: $session,
                business: $ctx->business,
                user: $ctx->user,
                channel: $ctx->channel,
                state: CopilotSession::STATE_IDLE,
                intent: 'advisory',
                context: [],
                text: 'You do not have permission in this workspace to view that data.',
            );
        }

        if ($toolResults === []) {
            return null;
        }

        $answer = $this->synthesizeDeterministicAdvisory($toolResults, $ctx->business->name);

        return $this->respond(
            session: $session,
            business: $ctx->business,
            user: $ctx->user,
            channel: $ctx->channel,
            state: CopilotSession::STATE_IDLE,
            intent: 'advisory',
            context: ['_active_skill' => 'advisory'],
            text: $answer,
            structured: ['kind' => 'advisory', 'tools_used' => array_keys($toolResults)],
        );
    }

    /**
     * @return list<string>
     */
    private function detectAdvisoryTools(string $text): array
    {
        $lower = strtolower(trim($text));
        $tools = [];

        if (preg_match('/\b(best customer|perfect customer|top customer|loyal customer|appreciation gift|holiday gift|who should i gift)\b/i', $lower)) {
            $tools[] = 'get_top_customers';
        }
        if (preg_match('/\b(improve collections|collection strategy|collections advice)\b/i', $lower)) {
            $tools[] = 'get_debtors_and_overdue';
        }
        if (preg_match('/\b(overloaded|workload|pending approvals|open tasks|operations summary)\b/i', $lower)) {
            $tools[] = 'get_workspace_operations_summary';
            $tools[] = 'get_team_directory';
        }
        if (preg_match('/\b(team directory|staff directory|who is on my team|active staff)\b/i', $lower)) {
            $tools[] = 'get_team_directory';
        }
        if (preg_match('/\b(financial pulse|cashflow|cash flow|ar vs ap|profitability)\b/i', $lower)) {
            $tools[] = 'get_financial_pulse';
        }
        if (preg_match('/\b(inventory alert|low stock|out of stock|reorder)\b/i', $lower)) {
            $tools[] = 'get_inventory_alerts';
        }

        return array_values(array_unique($tools));
    }

    /**
     * @param  array<string, array<string, mixed>>  $toolResults
     */
    private function synthesizeDeterministicAdvisory(array $toolResults, string $businessName): string
    {
        $sections = [];

        if (isset($toolResults['get_top_customers'])) {
            $top = $toolResults['get_top_customers']['top_customers'] ?? [];
            if ($top === []) {
                $sections[] = "*Top Customers ({$businessName})*: No paid customer invoices recorded yet.";
            } else {
                $best = $top[0];
                $lines = ["*Top Customer Recommendation ({$businessName})*:"];
                $lines[] = "• *#1 {$best['name']}* — {$best['total_paid_formatted']} paid across {$best['invoice_count']} invoice(s) ({$best['on_time_rate_percent']}% on-time rate).";
                foreach (array_slice($top, 1, 2) as $idx => $cust) {
                    $rank = $idx + 2;
                    $lines[] = "• *#{$rank} {$cust['name']}* — {$cust['total_paid_formatted']} paid ({$cust['invoice_count']} invoice(s), {$cust['on_time_rate_percent']}% on-time).";
                }
                $sections[] = implode("\n", $lines);
            }
        }

        if (isset($toolResults['get_debtors_and_overdue'])) {
            $d = $toolResults['get_debtors_and_overdue'];
            $sections[] = "*Collections & Overdue Snapshot*: {$d['overdue_receivables_formatted']} overdue across {$d['overdue_debtors_count']} debtor(s) (Total AR: {$d['total_receivables_formatted']}).";
        }

        if (isset($toolResults['get_financial_pulse'])) {
            $f = $toolResults['get_financial_pulse'];
            $sections[] = "*Financial Pulse ({$f['period']['from']} to {$f['period']['to']})*: Cash collected {$f['cash_collected_formatted']}, Expenses {$f['operating_expenses_formatted']}, Net cash profit {$f['net_cash_profit_formatted']}.";
        }

        if (isset($toolResults['get_workspace_operations_summary'])) {
            $o = $toolResults['get_workspace_operations_summary'];
            $sections[] = "*Operations Snapshot*: {$o['open_tasks_count']} open task(s) ({$o['overdue_tasks_count']} overdue), {$o['pending_approvals_count']} pending approval(s).";
        }

        if (isset($toolResults['get_team_directory'])) {
            $t = $toolResults['get_team_directory'];
            $sections[] = "*Team Directory*: {$t['active_count']} active member(s), {$t['suspended_count']} suspended ({$t['total_members']} total).";
        }

        if (isset($toolResults['get_inventory_alerts'])) {
            $i = $toolResults['get_inventory_alerts'];
            $sections[] = "*Inventory Alerts*: {$i['low_stock_count']} low-stock SKU(s), {$i['open_purchase_orders_count']} open purchase order(s).";
        }

        return implode("\n\n", $sections);
    }

    private function isNewQuestionOrIntentShift(string $text, string $activeSkillKey, array $recentHistory, ?CopilotContext $ctx = null): bool
    {
        if (app(AiComplexityClassifier::class)->isObviousContinuation($text)) {
            return false;
        }

        $ai = $this->ai ?? (app()->bound(AiGatewayService::class) ? app(AiGatewayService::class) : null);
        if ($ai !== null && $ai->hasExternalProvider()) {
            $historyLines = array_map(
                fn (array $m): string => strtoupper($m['role']).': '.mb_substr($m['content'], 0, 240),
                array_slice($recentHistory, -4),
            );
            $system = "You classify whether a user's message continues an active '{$activeSkillKey}' draft/flow or pivots to a new question/topic (including English or Nigerian Pidgin).\n"
                ."Recent turns:\n".implode("\n", $historyLines)."\n"
                .'Return ONLY JSON: {"is_intent_shift":true_or_false}';
            $res = $ai->generateJson($system, $text, ['tier' => AiGatewayService::TIER_FREE]);
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            if (array_key_exists('is_intent_shift', $data)) {
                return (bool) $data['is_intent_shift'];
            }
        }

        $lower = strtolower(trim($text));
        if (str_ends_with($lower, '?') || preg_match('/\b(abeg|wetin|how far|how much|where|how|what|why|who|when|which|tell me|show me|check|find|open)\b/i', $lower)) {
            return true;
        }

        $routed = $this->router->route($text, $this->registry, $recentHistory, $ctx);

        return $routed !== null && $routed->key() !== $activeSkillKey && $routed->keywordScore($text) >= 45;
    }

    private function tryCompoundSkillChain(string $text, CopilotContext $ctx, CopilotSession $session): ?CopilotResponseData
    {
        $subQueries = $this->planCompoundSteps($text, $ctx);
        if (count($subQueries) < 2) {
            return null;
        }

        $outputs = [];
        $lastSkillKey = null;
        $steps = array_slice($subQueries, 0, self::MAX_CHAIN_STEPS);

        foreach ($steps as $step) {
            $skill = isset($step['skill']) && is_string($step['skill'])
                ? $this->registry->findFor($step['skill'], $ctx)
                : null;
            $skill ??= $this->router->route($step['query'], $this->registry, $ctx->recentHistory, $ctx);
            if ($skill === null) {
                continue;
            }

            $reply = $skill->handlePrompt($step['query'], $ctx);
            if ($reply === null) {
                continue;
            }

            // Never auto-execute write/confirmation steps: pause immediately and ask user.
            $requiresConfirmation = $reply->state !== null && $reply->state !== CopilotSession::STATE_IDLE;
            if ($requiresConfirmation) {
                $prefix = $outputs !== [] ? implode("\n\n", $outputs)."\n\n---\n\n" : '';
                $merged = new CopilotReply(
                    text: $prefix.$reply->text,
                    state: $reply->state,
                    intent: $reply->intent,
                    context: $reply->context,
                    header: $reply->header,
                    footer: $reply->footer,
                    buttons: $reply->buttons,
                    listTitle: $reply->listTitle,
                    listItems: $reply->listItems,
                    structuredPayload: $reply->structuredPayload,
                    persistActiveSkill: $reply->persistActiveSkill,
                );

                return $this->applyReply($session, $ctx, $merged, $skill->key());
            }

            $outputs[] = $reply->text;
            $lastSkillKey = $skill->key();
        }

        if (count($outputs) < 2) {
            return null;
        }

        return $this->respond(
            $session,
            $ctx->business,
            $ctx->user,
            $ctx->channel,
            CopilotSession::STATE_IDLE,
            null,
            [],
            implode("\n\n", $outputs),
            null,
            null,
            ['active_skill' => $lastSkillKey],
        );
    }

    /**
     * @return list<array{skill?: string, query: string}>
     */
    private function planCompoundSteps(string $text, CopilotContext $ctx): array
    {
        $ai = $this->ai ?? (app()->bound(AiGatewayService::class) ? app(AiGatewayService::class) : null);
        if ($ai !== null && $ai->hasExternalProvider()) {
            $skillKeys = array_map(fn ($s) => $s->key(), $this->registry->availableFor($ctx));
            $system = 'Break compound multi-part requests into at most '.self::MAX_CHAIN_STEPS.' atomic queries. '
                .'For single-intent requests, return a 1-item array. Available skills: '.implode(', ', $skillKeys).'. '
                .'Return ONLY JSON: {"steps":[{"skill":"<key>","query":"<subquery>"}]}';
            $res = $ai->generateJson($system, $text, ['tier' => AiGatewayService::TIER_FREE]);
            $rawSteps = is_array($res['data']['steps'] ?? null) ? $res['data']['steps'] : [];
            $planned = [];
            foreach (array_slice($rawSteps, 0, self::MAX_CHAIN_STEPS) as $item) {
                if (is_array($item) && ! empty($item['query'])) {
                    $planned[] = [
                        'skill' => isset($item['skill']) ? (string) $item['skill'] : '',
                        'query' => trim((string) $item['query']),
                    ];
                }
            }
            if (count($planned) >= 2) {
                return $planned;
            }
        }

        $parts = preg_split('/\s+(?:and\s+also|also|and\s+then)\s+|;\s+/i', trim($text)) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), fn (string $p): bool => $p !== ''));

        if (count($parts) < 2) {
            return [];
        }

        return array_map(fn (string $p): array => ['query' => $p], array_slice($parts, 0, self::MAX_CHAIN_STEPS));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadWorkspacePreferences(Business $business): array
    {
        return $this->tenancy->runForBusiness($business, function (): array {
            if (! \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('assistant_workspace_memories')) {
                return [];
            }
            $row = AssistantWorkspaceMemory::where('key', 'workspace_preferences')->first();

            return is_array($row?->value) ? $row->value : [];
        });
    }

    private function maybeCaptureWorkspacePreference(Business $business, string $text, ?int $userId = null): void
    {
        $updates = [];
        if (preg_match('/\b(?:default\s+currency|use\s+currency)\s+(NGN|USD|GBP|EUR|KES|GHS|ZAR)\b/i', $text, $m)) {
            $updates['default_currency'] = strtoupper($m[1]);
        }
        if (preg_match('/\b(?:use|reply\s+in|speak)\s+(formal|casual|pidgin|concise)\s*(?:tone)?\b/i', $text, $m)) {
            $updates['tone'] = strtolower($m[1]);
        }
        if ($updates === []) {
            return;
        }

        $this->tenancy->runForBusiness($business, function () use ($updates, $userId): void {
            if (! \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('assistant_workspace_memories')) {
                return;
            }
            $existing = AssistantWorkspaceMemory::where('key', 'workspace_preferences')->first();
            $merged = array_merge(is_array($existing?->value) ? $existing->value : [], $updates);
            AssistantWorkspaceMemory::updateOrCreate(
                ['key' => 'workspace_preferences'],
                [
                    'category' => 'preference',
                    'value' => $merged,
                    'updated_by_user_id' => $userId,
                ],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $contextJson
     */
    private function summarizeDraftState(string $state, array $contextJson): string
    {
        $keys = array_filter(
            array_keys($contextJson),
            fn (string $k): bool => ! str_starts_with($k, '_'),
        );

        return "state={$state}; fields=".($keys !== [] ? implode(',', array_slice($keys, 0, 8)) : 'none');
    }

    private function checkWorkspaceAndMembership(User $user, Business $business): ?string
    {
        if ($user->is_suspended) {
            return 'Your '.PlatformBrand::name().' user account is currently suspended.';
        }

        if ($user->isSuspendedInBusiness($business->id) || ! $user->belongsToBusiness($business->id)) {
            return "You no longer have active access to {$business->name}. Use `switch` to pick another workspace.";
        }

        return match ($business->status) {
            'suspended' => "{$business->name} has been suspended by platform administration.",
            'archived' => "{$business->name} is archived and cannot issue documents.",
            'plan_locked' => "{$business->name} is locked under your current subscription plan. Upgrade to Enterprise to restore access.",
            default => null,
        };
    }

    private function handleAction(
        CopilotContext $ctx,
        CopilotSession $session,
        string $actionId,
    ): CopilotResponseData {
        if (str_starts_with($actionId, 'copilot:menu:')) {
            $cmd = substr($actionId, strlen('copilot:menu:'));
            if ($cmd === 'switch') {
                return $this->handleSwitchPrompt($session, $ctx->business, $ctx->user, $ctx->channel);
            }

            $skill = $this->registry->matchCommandFor($cmd, $ctx);
            if ($skill !== null) {
                $reply = $skill->handleCommand($cmd, $ctx);
                if ($reply !== null) {
                    return $this->applyReply($session, $ctx, $reply, $skill->key());
                }
            }

            return $this->handleMenu($session, $ctx);
        }

        if (str_starts_with($actionId, 'copilot:cancel:')) {
            return $this->respond(
                $session,
                $ctx->business,
                $ctx->user,
                $ctx->channel,
                CopilotSession::STATE_IDLE,
                null,
                [],
                'Draft discarded. Ask me to draft an invoice, quote, proforma, or check collections anytime.',
            );
        }

        if (str_starts_with($actionId, 'copilot:clarify:')) {
            $rest = substr($actionId, strlen('copilot:clarify:'));
            [$skillKey, $encodedPrompt] = array_pad(explode(':', $rest, 2), 2, '');
            $clarifiedSkill = $this->registry->findFor($skillKey, $ctx);
            $decodedPrompt = rawurldecode($encodedPrompt);
            if ($clarifiedSkill !== null && $decodedPrompt !== '') {
                $reply = $clarifiedSkill->handlePrompt($decodedPrompt, $ctx);
                if ($reply !== null) {
                    return $this->applyReply($session, $ctx, $reply, $clarifiedSkill->key());
                }
            }

            return $this->handleMenu($session, $ctx);
        }

        if (str_starts_with($actionId, 'copilot:switch_org:')) {
            $orgUuid = substr($actionId, strlen('copilot:switch_org:'));

            return $this->performOrgSwitch($session, $ctx->user, $ctx->channel, $orgUuid);
        }

        $skill = $this->registry->matchActionFor($actionId, $ctx);
        if ($skill !== null) {
            $reply = $skill->handleAction($actionId, $ctx);
            if ($reply !== null) {
                return $this->applyReply($session, $ctx, $reply, $skill->key());
            }
        }

        return $this->handleMenu($session, $ctx);
    }

    private function handleMenu(CopilotSession $session, CopilotContext $ctx): CopilotResponseData
    {
        $examples = [];
        $buttons = [];
        $commands = [];

        foreach ($this->registry->availableFor($ctx) as $skill) {
            foreach ($skill->promptExamples($ctx) as $example) {
                $examples[] = "• {$example}";
            }
            foreach ($skill->menuButtons($ctx) as $btn) {
                if (count($buttons) < 3) {
                    $buttons[] = $btn;
                }
            }
            foreach ($skill->commands() as $cmd) {
                if (! in_array($cmd, ['unpaid', 'collected', 'quote', 'proforma', 'proformas'], true)) {
                    $commands[] = $cmd;
                }
            }
        }

        $commands[] = 'switch';
        $commandLine = '• Commands: `'.implode('`, `', array_values(array_unique($commands))).'`';

        $text = "Hi {$ctx->user->name}! Active workspace: *{$ctx->business->name}*.\n\n"
            ."Ask me naturally in text"
            .($ctx->channel === CopilotSession::CHANNEL_WHATSAPP ? ' or voice note' : '')
            .":\n"
            .implode("\n", array_slice($examples, 0, 4))."\n"
            .$commandLine;

        $assistantName = $this->assistantName();

        return $this->respond(
            $session,
            $ctx->business,
            $ctx->user,
            $ctx->channel,
            CopilotSession::STATE_IDLE,
            null,
            [],
            $text,
            header: "{$assistantName} · {$ctx->business->name}",
            buttons: $buttons,
        );
    }

    private function handleSwitchPrompt(CopilotSession $session, Business $business, User $user, string $channel): CopilotResponseData
    {
        $orgs = $user->businesses()
            ->wherePivot('status', '!=', 'suspended')
            ->whereNotIn('businesses.status', ['suspended', 'archived', 'plan_locked'])
            ->orderBy('businesses.name')
            ->limit(10)
            ->get();

        if ($orgs->count() < 2) {
            return $this->respond(
                $session,
                $business,
                $user,
                $channel,
                CopilotSession::STATE_IDLE,
                null,
                [],
                "You currently have 1 active workspace (*{$business->name}*).",
            );
        }

        $lines = ["*Switch Active Workspace* (current: *{$business->name}*)\nReply with a workspace number or tap from the list:"];
        $listItems = [];
        $orgMap = [];
        foreach ($orgs->values() as $idx => $org) {
            $num = $idx + 1;
            $role = (string) ($org->pivot?->role ?? 'member');
            $lines[] = "{$num}. {$org->name} ({$role})";
            $listItems[] = [
                'id' => "copilot:switch_org:{$org->uuid}",
                'title' => Str::limit($org->name, 24, ''),
                'description' => ucfirst($role).($org->id === $business->id ? ' · Current' : ''),
            ];
            $orgMap[] = ['index' => (string) $num, 'uuid' => $org->uuid, 'name' => $org->name];
        }

        return $this->respond(
            $session,
            $business,
            $user,
            $channel,
            CopilotSession::STATE_AWAITING_ORG_SWITCH,
            'switch_org',
            ['orgs' => $orgMap],
            implode("\n", $lines),
            header: 'Switch Workspace',
            listTitle: 'Choose Workspace',
            listItems: $listItems,
        );
    }

    private function handleTypedOrgSwitch(CopilotSession $session, Business $business, User $user, string $channel, string $text): CopilotResponseData
    {
        $orgs = $session->context_json['orgs'] ?? [];
        $clean = strtolower(trim($text));
        foreach ($orgs as $entry) {
            if ($clean === (string) ($entry['index'] ?? '') || str_contains(strtolower((string) ($entry['name'] ?? '')), $clean)) {
                return $this->performOrgSwitch($session, $user, $channel, (string) $entry['uuid']);
            }
        }

        return $this->respond(
            $session,
            $business,
            $user,
            $channel,
            CopilotSession::STATE_AWAITING_ORG_SWITCH,
            'switch_org',
            $session->context_json ?? [],
            'Pick a workspace number from the list above, or reply `cancel`.',
        );
    }

    private function performOrgSwitch(CopilotSession $session, User $user, string $channel, string $orgUuid): CopilotResponseData
    {
        $target = Business::where('uuid', $orgUuid)->first();
        if (! $target || $this->checkWorkspaceAndMembership($user, $target) !== null) {
            return $this->respond(
                $session,
                $session->business,
                $user,
                $channel,
                CopilotSession::STATE_IDLE,
                null,
                [],
                'That workspace is unavailable or locked.',
            );
        }

        $updates = ['whatsapp_active_business_id' => $target->id];
        if ($channel === CopilotSession::CHANNEL_WEB) {
            $updates['active_business_id'] = $target->id;
        }
        $user->update($updates);
        $session->business_id = $target->id;
        $session->save();

        $role = $user->roleInBusiness($target) ?? 'member';

        return $this->respond(
            $session,
            $target,
            $user,
            $channel,
            CopilotSession::STATE_IDLE,
            null,
            [],
            "Switched active workspace to *{$target->name}* (role: {$role}). Send a command or describe what you want to create.",
            structured: ['switched_business_uuid' => $target->uuid, 'switched_business_name' => $target->name],
        );
    }

    private function applyReply(
        CopilotSession $session,
        CopilotContext $ctx,
        CopilotReply $reply,
        string $skillKey,
    ): CopilotResponseData {
        $context = $reply->context;
        if ($reply->persistActiveSkill && $reply->state !== CopilotSession::STATE_IDLE) {
            $context['_active_skill'] = $skillKey;
        } else {
            unset($context['_active_skill']);
        }

        return $this->respond(
            $session,
            $ctx->business,
            $ctx->user,
            $ctx->channel,
            $reply->state,
            $reply->intent,
            $context,
            $reply->text,
            header: $reply->header,
            footer: $reply->footer,
            buttons: $reply->buttons,
            listTitle: $reply->listTitle,
            listItems: $reply->listItems,
            structured: $reply->structuredPayload,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array{id: string, title: string}>  $buttons
     * @param  list<array{id: string, title: string, description?: ?string}>  $listItems
     * @param  array<string, mixed>  $structured
     */
    private function respond(
        CopilotSession $session,
        Business $business,
        User $user,
        string $channel,
        string $state,
        ?string $intent,
        array $context,
        string $text,
        ?string $header = null,
        ?string $footer = null,
        array $buttons = [],
        ?string $listTitle = null,
        array $listItems = [],
        array $structured = [],
    ): CopilotResponseData {
        $session->update([
            'state' => $state,
            'intent' => $intent,
            'context_json' => $context,
            'business_id' => $business->id,
            'expires_at' => now()->addMinutes(self::SESSION_TTL_MINUTES),
        ]);

        $response = new CopilotResponseData(
            sessionUuid: $session->uuid,
            state: $state,
            text: $text,
            header: $header,
            footer: $footer,
            buttons: $buttons,
            listTitle: $listTitle,
            listItems: $listItems,
            structuredPayload: $structured,
        );

        $this->recordMessage($session, $business, $user, $channel, 'assistant', $text, [
            'buttons' => $buttons,
            'list_title' => $listTitle,
            'list_items' => $listItems,
            'structured_payload' => $structured,
        ]);

        return $response;
    }

    private function assistantName(): string
    {
        $configured = trim((string) config('services.ai.assistant_name', 'Judith'));

        return $configured !== '' ? $configured : 'Judith';
    }

    private function humanizeActionId(?string $actionId): string
    {
        $id = trim((string) $actionId);
        if ($id === '') {
            return '';
        }

        if (str_starts_with($id, 'copilot:cancel:')) {
            return 'Cancel';
        }
        if (str_starts_with($id, 'copilot:confirm_send:')) {
            return 'Confirm & Send';
        }
        if (str_starts_with($id, 'copilot:save_draft:')) {
            return 'Save as Draft';
        }
        if (str_starts_with($id, 'copilot:nudge:')) {
            return 'Send payment reminder';
        }
        if (str_starts_with($id, 'copilot:convert:')) {
            return 'Convert quote to invoice';
        }
        if (str_starts_with($id, 'copilot:switch_org:')) {
            return 'Switch workspace';
        }
        if (str_starts_with($id, 'copilot:select_customer:')) {
            return str_ends_with($id, ':new') ? 'Create new customer' : 'Select customer';
        }
        if (str_starts_with($id, 'copilot:menu:')) {
            $cmd = substr($id, strlen('copilot:menu:'));

            return match ($cmd) {
                'pending' => 'Pending invoices',
                'overdue' => 'Overdue alerts',
                'paid' => 'Paid this week',
                'quotes' => 'Open quotes',
                'revenue' => 'Revenue summary',
                'support' => 'Contact human support',
                'switch' => 'Switch workspace',
                default => ucfirst(str_replace(['_', '-'], ' ', $cmd)),
            };
        }
        if ($id === 'copilot:customers:confirm') {
            return 'Confirm & Create Customer';
        }
        if ($id === 'copilot:customers:cancel') {
            return 'Cancel Customer Draft';
        }
        if ($id === 'copilot:finance:confirm_expense') {
            return 'Confirm & Record Expense';
        }
        if ($id === 'copilot:finance:cancel') {
            return 'Cancel Expense';
        }
        if (str_starts_with($id, 'copilot:collections:exec:')) {
            return str_ends_with($id, ':approve') ? 'Confirm & Issue Receipt' : 'Reject Transfer Proof';
        }
        if (str_starts_with($id, 'copilot:assist:')) {
            $sub = substr($id, strlen('copilot:assist:'));

            return match ($sub) {
                'handoff' => 'Talk to human support',
                'create_ticket' => 'Create Support Ticket',
                'revenue' => 'How much have I made?',
                'navigation' => 'Help me find a feature',
                default => ucfirst(str_replace([':', '_', '-'], ' ', $sub)),
            };
        }

        if (str_starts_with($id, 'copilot:')) {
            $parts = explode(':', $id);

            return ucfirst(str_replace(['_', '-'], ' ', $parts[2] ?? $parts[1] ?? 'Selected option'));
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>|null  $structuredPayload
     */
    private function recordMessage(
        CopilotSession $session,
        Business $business,
        User $user,
        string $channel,
        string $role,
        string $content,
        ?array $structuredPayload = null,
    ): void {
        CopilotMessage::create([
            'copilot_session_id' => $session->id,
            'business_id' => $business->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'role' => $role,
            'content' => Str::limit($content, 4000, ''),
            'structured_payload' => $structuredPayload,
            'created_at' => now(),
        ]);
    }
}
