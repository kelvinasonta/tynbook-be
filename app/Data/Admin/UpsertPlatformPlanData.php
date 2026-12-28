<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpsertPlatformPlanRequest;

readonly class UpsertPlatformPlanData
{
    /**
     * @param  list<string>|null  $modules
     * @param  list<string>|null  $features
     */
    public function __construct(
        public string $planKey,
        public string $name,
        public int $priceKobo,
        public ?int $monthlyInvoicesLimit,
        public ?int $teamMembersLimit,
        public ?array $modules,
        public ?array $features,
        public bool $isActive,
    ) {}

    public static function fromRequest(UpsertPlatformPlanRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            planKey: (string) $validated['plan_key'],
            name: (string) $validated['name'],
            priceKobo: (int) $validated['price_kobo'],
            monthlyInvoicesLimit: isset($validated['monthly_invoices_limit']) ? (int) $validated['monthly_invoices_limit'] : null,
            teamMembersLimit: isset($validated['team_members_limit']) ? (int) $validated['team_members_limit'] : null,
            modules: isset($validated['modules']) ? array_values($validated['modules']) : null,
            features: isset($validated['features']) ? array_values($validated['features']) : null,
            isActive: (bool) ($validated['is_active'] ?? true),
        );
    }
}
