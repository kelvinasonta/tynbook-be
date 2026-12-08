<?php

namespace Modules\Crm\Actions;

use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Lead;

class DeleteLeadAction
{
    public function execute(int $leadId): void
    {
        $lead = Lead::findOrFail($leadId);

        CrmActivity::where('entity_type', 'lead')
            ->where('entity_id', $lead->id)
            ->delete();
        $lead->delete();
    }
}
