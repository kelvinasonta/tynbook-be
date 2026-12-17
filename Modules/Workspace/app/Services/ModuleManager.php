<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Actions\UpdateEnabledModulesAction;
use Modules\Workspace\Models\Business;

class ModuleManager
{
    public function __construct(
        private readonly UpdateEnabledModulesAction $updateEnabledModulesAction,
    ) {}
    /**
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return array_values(config('modules.modules', []));
    }

    /**
     * @return list<string>
     */
    public function defaultEnabledKeys(): array
    {
        return collect(config('modules.modules', []))
            ->filter(fn (array $mod) => (bool) ($mod['default_enabled'] ?? false))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function enabledFor(Business $business): array
    {
        $configured = $business->enabled_modules;
        if (! is_array($configured)) {
            $enabled = $this->defaultEnabledKeys();
        } else {
            $validKeys = array_keys(config('modules.modules', []));
            $enabled = array_values(array_intersect($configured, $validKeys));
        }

        // Core mandatory modules cannot be switched off
        foreach (config('modules.modules', []) as $key => $meta) {
            if (! ($meta['optional'] ?? true) && ! in_array($key, $enabled, true)) {
                $enabled[] = $key;
            }
        }

        return array_values(array_unique($enabled));
    }

    public function isEnabled(Business $business, string $moduleKey): bool
    {
        return in_array($moduleKey, $this->enabledFor($business), true);
    }

    /**
     * @param  list<string>  $requested
     */
    public function updateEnabledModules(Business $business, array $requested): Business
    {
        $validKeys = array_keys(config('modules.modules', []));
        $clean = array_values(array_intersect($requested, $validKeys));

        foreach (config('modules.modules', []) as $key => $meta) {
            if (! ($meta['optional'] ?? true) && ! in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }

        return $this->updateEnabledModulesAction->execute($business, $clean);
    }
}
