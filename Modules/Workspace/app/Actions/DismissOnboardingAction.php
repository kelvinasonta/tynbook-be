<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;

class DismissOnboardingAction
{
    public function execute(Business $business): Business
    {
        $business->forceFill(['onboarding_dismissed_at' => now()])->save();

        return $business->fresh();
    }
}
