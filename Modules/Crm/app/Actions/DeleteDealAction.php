<?php

namespace Modules\Crm\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;

class DeleteDealAction
{
    public function execute(int $dealId): void
    {
        DB::connection('tenant')->transaction(function () use ($dealId): void {
            $deal = Deal::whereKey($dealId)->lockForUpdate()->firstOrFail();

            CrmActivity::where('entity_type', 'deal')
                ->where('entity_id', $deal->id)
                ->delete();

            $deal->delete();
        });
    }
}
