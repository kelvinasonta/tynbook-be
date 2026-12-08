<?php

namespace Modules\Crm\Actions;

use Modules\Shared\Models\Tenant\CrmActivity;

class CompleteActivityAction
{
    public function execute(int $activityId): CrmActivity
    {
        $activity = CrmActivity::findOrFail($activityId);

        if ($activity->completed_at === null) {
            $activity->update(['completed_at' => now()]);
        }

        return $activity->fresh();
    }
}
