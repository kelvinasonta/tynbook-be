<?php

namespace Modules\Workspace\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Shared\Models\ExportJob;
use Modules\Workspace\Models\Business;

class ManageExportJobsAction
{
    /**
     * @return Collection<int, ExportJob>
     */
    public function listForBusiness(Business $business): Collection
    {
        ExportJob::where('business_id', $business->id)
            ->where('status', ExportJob::STATUS_READY)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['status' => ExportJob::STATUS_EXPIRED]);

        return ExportJob::where('business_id', $business->id)
            ->with('user:id,uuid,name,email')
            ->orderByDesc('id')
            ->limit(25)
            ->get();
    }

    public function markExpired(ExportJob $exportJob): void
    {
        $exportJob->update(['status' => ExportJob::STATUS_EXPIRED]);
    }
}
