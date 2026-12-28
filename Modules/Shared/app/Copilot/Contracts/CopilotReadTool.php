<?php

namespace Modules\Shared\Copilot\Contracts;

use Modules\Shared\Copilot\CopilotContext;

interface CopilotReadTool
{
    public function name(): string;

    public function description(): string;

    /**
     * @return list<string>
     */
    public function requiredPermissions(): array;

    public function requiredModule(): ?string;

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(CopilotContext $ctx, array $args = []): array;
}
