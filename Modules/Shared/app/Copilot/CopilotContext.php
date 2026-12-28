<?php

namespace Modules\Shared\Copilot;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

readonly class CopilotContext
{
    public const CHANNEL_WEB = 'web';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const STATE_IDLE = 'idle';

    public const STATE_AWAITING_ORG_SWITCH = 'awaiting_org_switch';

    public const STATE_AWAITING_CUSTOMER_SELECTION = 'awaiting_customer_selection';

    public const STATE_AWAITING_MISSING_FIELDS = 'awaiting_missing_fields';

    public const STATE_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    /**
     * @param  array<string, mixed>  $contextJson
     * @param  list<string>  $permissions
     * @param  list<array{role: string, content: string}>  $recentHistory
     * @param  array<string, bool>  $enabledFeatures
     * @param  list<string>  $enabledModules
     */
    public function __construct(
        public User $user,
        public Business $business,
        public string $channel,
        public string $sessionUuid,
        public string $sessionState,
        public ?string $sessionIntent,
        public array $contextJson,
        public array $permissions,
        public string $sourceType = 'text',
        public ?string $ipAddress = null,
        public ?string $activeSkill = null,
        public array $recentHistory = [],
        public ?string $currentPage = null,
        public array $enabledFeatures = [],
        public array $enabledModules = [],
    ) {}

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function hasFeature(string $feature): bool
    {
        if (array_key_exists($feature, $this->enabledFeatures)) {
            return (bool) $this->enabledFeatures[$feature];
        }

        return (bool) config("features.{$feature}", false);
    }

    public function isModuleEnabled(string $moduleKey): bool
    {
        $featureKey = match ($moduleKey) {
            'sales_orders' => 'crm',
            'communications' => 'notifications',
            default => $moduleKey,
        };

        $globalFeatures = config('features', []);
        if (
            array_key_exists($featureKey, $this->enabledFeatures)
            || (is_array($globalFeatures) && array_key_exists($featureKey, $globalFeatures))
        ) {
            if (! $this->hasFeature($featureKey)) {
                return false;
            }
        }

        if (
            $moduleKey !== $featureKey
            && (array_key_exists($moduleKey, $this->enabledFeatures)
                || (is_array($globalFeatures) && array_key_exists($moduleKey, $globalFeatures)))
        ) {
            if (! $this->hasFeature($moduleKey)) {
                return false;
            }
        }

        $modulesConfig = config('modules.modules', []);
        if (is_array($modulesConfig) && array_key_exists($moduleKey, $modulesConfig)) {
            if ($this->enabledModules !== []) {
                return in_array($moduleKey, $this->enabledModules, true);
            }

            if (! empty($modulesConfig[$moduleKey]['non_optional'])) {
                return true;
            }

            $bizModules = $this->business->enabled_modules;
            if (! is_array($bizModules)) {
                return (bool) ($modulesConfig[$moduleKey]['default_enabled'] ?? false);
            }

            return in_array($moduleKey, $bizModules, true);
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function activeModuleKeys(): array
    {
        $candidates = array_unique(array_merge(
            array_keys(array_filter($this->enabledFeatures)),
            array_keys(is_array(config('modules.modules', [])) ? config('modules.modules', []) : []),
        ));

        $active = [];
        foreach ($candidates as $key) {
            if (is_string($key) && $key !== '' && ! str_starts_with($key, 'auth_') && $key !== 'copilot' && $this->isModuleEnabled($key)) {
                $active[] = $key;
            }
        }

        return array_values($active);
    }
}
