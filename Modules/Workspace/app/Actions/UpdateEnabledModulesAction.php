<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;

class UpdateEnabledModulesAction
{
    /**
     * @param  list<string>  $modules
     */
    public function execute(Business $business, array $modules): Business
    {
        $business->update([
            'enabled_modules' => array_values(array_unique($modules)),
        ]);

        return $business->fresh();
    }
}
