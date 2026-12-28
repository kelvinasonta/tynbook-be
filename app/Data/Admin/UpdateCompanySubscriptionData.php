<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpdateCompanySubscriptionRequest;

readonly class UpdateCompanySubscriptionData
{
    /**
     * @param  list<string>|null  $enabledModules
     */
    public function __construct(
        public bool $hasPlan,
        public ?string $plan,
        public bool $hasSubscriptionStatus,
        public ?string $subscriptionStatus,
        public bool $hasPlanRenewsAt,
        public mixed $planRenewsAt,
        public bool $hasEnabledModules,
        public ?array $enabledModules,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(UpdateCompanySubscriptionRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            hasPlan: array_key_exists('plan', $validated),
            plan: isset($validated['plan']) ? (string) $validated['plan'] : null,
            hasSubscriptionStatus: array_key_exists('subscription_status', $validated),
            subscriptionStatus: isset($validated['subscription_status']) ? (string) $validated['subscription_status'] : null,
            hasPlanRenewsAt: array_key_exists('plan_renews_at', $validated),
            planRenewsAt: $validated['plan_renews_at'] ?? null,
            hasEnabledModules: array_key_exists('enabled_modules', $validated),
            enabledModules: isset($validated['enabled_modules']) && is_array($validated['enabled_modules'])
                ? array_values($validated['enabled_modules'])
                : null,
            ipAddress: $request->ip(),
        );
    }
}
