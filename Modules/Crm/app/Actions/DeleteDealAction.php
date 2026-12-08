<?php

namespace Modules\Crm\Actions;

use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;

class DeleteDealAction
{
    public function execute(int $dealId): void
    {
        $deal = Deal::findOrFail($dealId);

        CrmActivity::where('entity_type', 'deal')
            ->where('entity_id', $deal->id)
            ->delete();
        $deal->delete();
    }
}
