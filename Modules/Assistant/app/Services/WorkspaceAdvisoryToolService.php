<?php

namespace Modules\Assistant\Services;

use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Services\AuditLogger;
use Throwable;

class WorkspaceAdvisoryToolService
{
    public function __construct(
        private readonly CopilotReadToolRegistry $registry,
        private readonly AuditLogger $audit,
        private readonly AiGatewayService $ai,
    ) {}

    /**
     * @param  array<string, mixed>  $args
     * @return array{ok: bool, tool: string, data?: array<string, mixed>, error?: string}
     */
    public function executeTool(CopilotContext $ctx, string $toolName, array $args = []): array
    {
        $startedAt = microtime(true);
        $tool = $this->registry->find($toolName);
        $sanitizedArgs = $this->sanitizeArgs($args);

        if ($tool === null) {
            $this->logAudit($ctx, $toolName, $sanitizedArgs, $startedAt, 'not_found');

            return ['ok' => false, 'tool' => $toolName, 'error' => 'Tool not found.'];
        }

        $module = $tool->requiredModule();
        if ($module !== null && ! $ctx->isModuleEnabled($module)) {
            $this->logAudit($ctx, $toolName, $sanitizedArgs, $startedAt, 'module_disabled');

            return ['ok' => false, 'tool' => $toolName, 'reason' => 'module_disabled', 'error' => 'Tool not available.'];
        }

        $requiredPerms = $tool->requiredPermissions();
        if ($requiredPerms !== [] && ! collect($requiredPerms)->contains(fn (string $p): bool => $ctx->hasPermission($p))) {
            $this->logAudit($ctx, $toolName, $sanitizedArgs, $startedAt, 'forbidden');

            return ['ok' => false, 'tool' => $toolName, 'reason' => 'forbidden', 'error' => 'Insufficient permissions for this tool.'];
        }

        try {
            // Never allow LLM-supplied business_id to override authenticated workspace context
            unset($sanitizedArgs['business_id'], $sanitizedArgs['organization_id']);
            $data = $tool->execute($ctx, $sanitizedArgs);
            $this->logAudit($ctx, $toolName, $sanitizedArgs, $startedAt, 'success');

            return ['ok' => true, 'tool' => $toolName, 'data' => $data];
        } catch (Throwable $e) {
            $this->logAudit($ctx, $toolName, $sanitizedArgs, $startedAt, 'error:'.mb_substr($e->getMessage(), 0, 120));

            return ['ok' => false, 'tool' => $toolName, 'error' => 'Unable to retrieve workspace data.'];
        }
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function sanitizeArgs(array $args): array
    {
        $redacted = [];
        foreach ($args as $k => $v) {
            $key = (string) $k;
            if (preg_match('/(password|secret|token|key|authorization)/i', $key)) {
                $redacted[$key] = '[REDACTED]';
            } elseif (is_scalar($v) || $v === null) {
                $redacted[$key] = $v;
            } elseif (is_array($v)) {
                $redacted[$key] = array_slice($v, 0, 10);
            }
        }

        return $redacted;
    }

    /**
     * @param  array<string, mixed>  $sanitizedArgs
     */
    private function logAudit(
        CopilotContext $ctx,
        string $toolName,
        array $sanitizedArgs,
        float $startedAt,
        string $outcome,
    ): void {
        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $lastMeta = $this->ai->lastCallMeta();
        $provider = $lastMeta['provider'] ?? $this->ai->configuredProvider();
        $tier = $lastMeta['tier'] ?? null;
        $model = $lastMeta['model'] ?? match ($provider) {
            'gemini' => (string) config('services.ai.gemini.model', 'gemini-2.5-flash'),
            'openai' => (string) config('services.ai.openai.model', 'gpt-4o-mini'),
            'deepseek' => (string) config('services.ai.deepseek.model', 'deepseek-chat'),
            'anthropic' => (string) config('services.ai.anthropic.model', 'claude-sonnet-4-6'),
            'groq' => (string) config('services.ai.groq.model', 'llama-3.1-8b-instant'),
            'openrouter' => (string) config('services.ai.openrouter.model', 'meta-llama/llama-3.3-70b-instruct:free'),
            default => 'local',
        };
        $usage = $lastMeta['usage'] ?? ['prompt_tokens' => 0, 'completion_tokens' => 0];

        $this->audit->log(
            $ctx->business,
            $ctx->user,
            'copilot.tool_called',
            null,
            [
                'user_id' => $ctx->user->id,
                'business_id' => $ctx->business->id,
                'session_uuid' => $ctx->sessionUuid,
                'tool_name' => $toolName,
                'sanitized_args' => $sanitizedArgs,
                'tier' => $tier,
                'provider' => $provider,
                'model' => $model,
                'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
                'completion_tokens' => $usage['completion_tokens'] ?? 0,
                'latency_ms' => $latencyMs,
                'outcome' => $outcome,
            ],
            $ctx->ipAddress,
        );
    }
}
