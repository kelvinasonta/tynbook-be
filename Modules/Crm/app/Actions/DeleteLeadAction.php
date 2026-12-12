<?php

namespace Modules\Crm\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;

class DeleteLeadAction
{
    public function execute(int $leadId): void
    {
        DB::connection('tenant')->transaction(function () use ($leadId): void {
            $lead = Lead::whereKey($leadId)->lockForUpdate()->firstOrFail();

            if ($lead->converted_customer_id !== null) {
                throw new InvalidArgumentException('Converted leads cannot be deleted.');
            }

            Deal::where('lead_id', $lead->id)->update(['lead_id' => null]);

            CrmActivity::where('entity_type', 'lead')
                ->where('entity_id', $lead->id)
                ->delete();

            $lead->delete();
        });
    }
}
