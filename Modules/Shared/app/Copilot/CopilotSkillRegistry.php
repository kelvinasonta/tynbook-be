<?php

namespace Modules\Shared\Copilot;

use Modules\Shared\Copilot\Contracts\CopilotSkill;

class CopilotSkillRegistry
{
    /** @var array<string, CopilotSkill> */
    private array $skills = [];

    public function register(CopilotSkill $skill): void
    {
        $this->skills[$skill->key()] = $skill;
    }

    /**
     * @return list<CopilotSkill>
     */
    public function all(): array
    {
        return array_values($this->skills);
    }

    public function isAvailable(CopilotSkill $skill, CopilotContext $ctx): bool
    {
        $module = $skill->requiredModule();

        return $module === null || $ctx->isModuleEnabled($module);
    }

    /**
     * @return list<CopilotSkill>
     */
    public function availableFor(CopilotContext $ctx): array
    {
        return array_values(array_filter(
            $this->skills,
            fn (CopilotSkill $skill): bool => $this->isAvailable($skill, $ctx),
        ));
    }

    public function find(string $key): ?CopilotSkill
    {
        return $this->skills[$key] ?? null;
    }

    public function findFor(string $key, CopilotContext $ctx): ?CopilotSkill
    {
        $skill = $this->find($key);

        return $skill !== null && $this->isAvailable($skill, $ctx) ? $skill : null;
    }

    public function matchCommand(string $command): ?CopilotSkill
    {
        return $this->matchCommandInSkills($command, array_values($this->skills));
    }

    public function matchCommandFor(string $command, CopilotContext $ctx): ?CopilotSkill
    {
        return $this->matchCommandInSkills($command, $this->availableFor($ctx));
    }

    public function matchAction(string $actionId): ?CopilotSkill
    {
        return $this->matchActionInSkills($actionId, array_values($this->skills));
    }

    public function matchActionFor(string $actionId, CopilotContext $ctx): ?CopilotSkill
    {
        return $this->matchActionInSkills($actionId, $this->availableFor($ctx));
    }

    /**
     * @param  list<CopilotSkill>  $skills
     */
    private function matchCommandInSkills(string $command, array $skills): ?CopilotSkill
    {
        $normalized = strtolower(trim($command));
        if ($normalized === '') {
            return null;
        }

        foreach ($skills as $skill) {
            if (in_array($normalized, $skill->commands(), true)) {
                return $skill;
            }
        }

        return null;
    }

    /**
     * @param  list<CopilotSkill>  $skills
     */
    private function matchActionInSkills(string $actionId, array $skills): ?CopilotSkill
    {
        foreach ($skills as $skill) {
            foreach ($skill->actionPrefixes() as $prefix) {
                if (str_starts_with($actionId, $prefix)) {
                    return $skill;
                }
            }
        }

        return null;
    }
}
