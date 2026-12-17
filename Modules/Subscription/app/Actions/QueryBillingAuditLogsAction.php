<?php

namespace Modules\Subscription\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;

class QueryBillingAuditLogsAction
{
    /**
     * @return Collection<int, AuditLog>
     */
    public function execute(Business $business): Collection
    {
        return AuditLog::where('business_id', $business->id)
            ->with('user:id,uuid,name,email')
            ->latest()
            ->limit(100)
            ->get();
    }
}
