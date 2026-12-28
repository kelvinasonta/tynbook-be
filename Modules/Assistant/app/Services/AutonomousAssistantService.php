<?php

namespace Modules\Assistant\Services;

use Modules\Shared\Copilot\CopilotContext;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Shared\Services\PlatformBrand;

class AutonomousAssistantService
{
    public function __construct(
        private readonly AiGatewayService $ai,
    ) {}

    /**
     * Let the configured LLM phrase a guided workflow prompt naturally around deterministic facts,
     * falling back immediately to $fallbackText when offline or if the provider fails.
     *
     * @param  array<string, mixed>  $facts
     */
    public function phraseStep(CopilotContext $ctx, string $stepGoal, array $facts, string $fallbackText): string
    {
        if (! $this->ai->hasExternalProvider()) {
            return $fallbackText;
        }

        $assistantName = trim((string) config('services.ai.assistant_name', 'Judith')) ?: 'Judith';
        $historyLines = array_map(
            fn (array $m) => strtoupper($m['role']).': '.mb_substr($m['content'], 0, 180),
            array_slice($ctx->recentHistory, -4),
        );

        $brandName = PlatformBrand::name();
        $system = "You are {$assistantName}, a sharp, warm human-like teammate on {$ctx->business->name}'s {$brandName} workspace.\n"
            ."Write ONE short, natural reply (1-2 crisp sentences, zero filler, no robotic openers).\n"
            ."Goal: {$stepGoal}\n"
            ."Facts (do NOT invent anything outside these facts): ".json_encode($facts)."\n"
            .($historyLines !== [] ? "Recent chat:\n".implode("\n", $historyLines)."\n" : '')
            .'Return ONLY JSON: {"text":"string"}';

        $res = $this->ai->generateJson($system, (string) ($facts['user_message'] ?? $stepGoal), [
            'tier' => AiGatewayService::TIER_FREE,
            'temperature' => 0.4,
            'timeout' => 10,
        ]);

        $text = trim((string) ($res['data']['text'] ?? ''));

        return $text !== '' ? $text : $fallbackText;
    }
}
