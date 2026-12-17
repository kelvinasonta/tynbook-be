<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;

class UpdateWorkspaceFocusAction
{
    public function execute(Business $business, string $focusMode): Business
    {
        $business->update(['focus_mode' => $focusMode]);

        return $business->fresh();
    }
}
