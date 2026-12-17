<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class SetActiveBusinessAction
{
    public function execute(User $user, Business $business): void
    {
        if ($user->active_business_id === $business->id) {
            return;
        }

        $user->forceFill(['active_business_id' => $business->id])->save();
    }
}
