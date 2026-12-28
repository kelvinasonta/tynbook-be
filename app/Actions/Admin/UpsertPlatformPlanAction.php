<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpsertPlatformPlanData;
use Modules\Subscription\Models\PlatformPlan;
use Modules\Subscription\Services\EntitlementService;

class UpsertPlatformPlanAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
    ) {}

    public function execute(UpsertPlatformPlanData $data): PlatformPlan
    {
        $existing = PlatformPlan::where('plan_key', $data->planKey)->first();

        $attributes = [
            'name' => $data->name,
            'price_kobo' => $data->priceKobo,
            'monthly_invoices_limit' => $data->monthlyInvoicesLimit,
            'team_members_limit' => $data->teamMembersLimit,
            'is_active' => $data->isActive,
        ];

        if ($data->modules !== null) {
            $attributes['modules'] = $data->modules;
        } elseif (! $existing) {
            $attributes['modules'] = array_keys(config('modules.modules', []));
        }

        if ($data->features !== null) {
            $attributes['features'] = $data->features;
        }

        $plan = PlatformPlan::updateOrCreate(
            ['plan_key' => $data->planKey],
            $attributes,
        );

        $this->entitlements->forgetPlansCache();

        return $plan;
    }
}
