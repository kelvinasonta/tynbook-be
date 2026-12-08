<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateRetentionAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, int $retentionDays, ?string $ip): Business
    {
        $before = ['audit_retention_days' => (int) ($business->audit_retention_days ?: 2555)];
        $business->forceFill([
            'audit_retention_days' => $retentionDays,
        ])->save();

        $fresh = $business->fresh();
        $changes = AuditLogger::diff($before, ['audit_retention_days' => $fresh->audit_retention_days], ['audit_retention_days']);

        $this->audit->log($fresh, $actor, 'ownership.retention_updated', $fresh, [
            'changes' => $changes,
        ], $ip);

        return $fresh;
    }
}
