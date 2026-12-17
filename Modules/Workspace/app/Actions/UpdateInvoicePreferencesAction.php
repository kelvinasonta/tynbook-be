<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;

class UpdateInvoicePreferencesAction
{
    /**
     * @param  array<string, bool>  $preferences
     */
    public function execute(Business $organization, array $preferences): Business
    {
        $organization->update(['invoice_preferences' => $preferences]);

        return $organization->fresh();
    }
}
