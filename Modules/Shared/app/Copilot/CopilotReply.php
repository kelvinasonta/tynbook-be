<?php

namespace Modules\Shared\Copilot;

readonly class CopilotReply
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<array{id: string, title: string}>  $buttons
     * @param  list<array{id: string, title: string, description?: ?string}>  $listItems
     * @param  array<string, mixed>  $structuredPayload
     */
    public function __construct(
        public string $text,
        public string $state = CopilotContext::STATE_IDLE,
        public ?string $intent = null,
        public array $context = [],
        public ?string $header = null,
        public ?string $footer = null,
        public array $buttons = [],
        public ?string $listTitle = null,
        public array $listItems = [],
        public array $structuredPayload = [],
        public bool $persistActiveSkill = false,
    ) {}
}
