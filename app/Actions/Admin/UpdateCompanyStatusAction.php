<?php

namespace App\Actions\Admin;

use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class UpdateCompanyStatusAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, Business $business, string $status, ?string $reason, ?string $ipAddress = null): Business
    {
        $previous = $business->status;
        $business->update(['status' => $status]);
        $fresh = $business->fresh()->load('owner:id,name,email')->loadCount('users');

        $this->audit->log($fresh, $admin, 'admin.company_status_updated', $fresh, [
            'from' => $previous,
            'to' => $status,
            'reason' => $reason,
        ], $ipAddress);

        return $fresh;
    }
}
