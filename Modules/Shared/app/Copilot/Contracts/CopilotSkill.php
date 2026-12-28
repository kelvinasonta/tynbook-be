<?php

namespace Modules\Shared\Copilot\Contracts;

use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;

interface CopilotSkill
{
    /**
     * Unique machine key for this skill (e.g. 'invoicing', 'crm', 'projects').
     */
    public function key(): string;

    /**
     * Module or feature key required for this skill to be exposed (null = always available).
     */
    public function requiredModule(): ?string;

    /**
     * Human-readable module label shown in help menus.
     */
    public function label(): string;

    /**
     * Concise capability description used by the AI intent router.
     */
    public function intentDescription(): string;

    /**
     * Lowercase command keywords owned by this skill (e.g. ['pending', 'overdue']).
     *
     * @return list<string>
     */
    public function commands(): array;

    /**
     * Interactive button/list ID prefixes owned by this skill (e.g. ['copilot:crm:']).
     *
     * @return list<string>
     */
    public function actionPrefixes(): array;

    /**
     * Interactive buttons contributed to the main Copilot menu.
     *
     * @return list<array{id: string, title: string}>
     */
    public function menuButtons(CopilotContext $ctx): array;

    /**
     * Example prompts contributed to the Copilot menu help message.
     *
     * @return list<string>
     */
    public function promptExamples(CopilotContext $ctx): array;

    /**
     * Deterministic keyword score (0-100) for fallback intent routing without an external LLM.
     */
    public function keywordScore(string $prompt): int;

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply;

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply;

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply;

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply;
}
