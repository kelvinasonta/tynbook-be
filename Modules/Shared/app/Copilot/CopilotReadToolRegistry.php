<?php

namespace Modules\Shared\Copilot;

use Modules\Shared\Copilot\Contracts\CopilotReadTool;

class CopilotReadToolRegistry
{
    /** @var array<string, CopilotReadTool> */
    private array $tools = [];

    public function register(CopilotReadTool $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    public function find(string $name): ?CopilotReadTool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return list<CopilotReadTool>
     */
    public function all(): array
    {
        return array_values($this->tools);
    }

    /**
     * @return list<CopilotReadTool>
     */
    public function authorizedFor(CopilotContext $ctx): array
    {
        $allowed = [];
        foreach ($this->tools as $tool) {
            $module = $tool->requiredModule();
            if ($module !== null && ! $ctx->isModuleEnabled($module)) {
                continue;
            }
            $perms = $tool->requiredPermissions();
            if ($perms !== [] && ! collect($perms)->contains(fn (string $p): bool => $ctx->hasPermission($p))) {
                continue;
            }
            $allowed[] = $tool;
        }

        return $allowed;
    }
}
