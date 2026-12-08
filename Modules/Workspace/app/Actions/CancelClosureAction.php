<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class CancelClosureAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, ?string $ip): Business
    {
        $beforeStatus = $business->status;
        $business->forceFill([
            'status' => 'active',
            'closure_requested_at' => null,
            'closure_scheduled_for' => null,
            'closure_reason' => null,
            'closed_by' => null,
        ])->save();

        $fresh = $business->fresh();

        $this->audit->log($fresh, $actor, 'ownership.closure_cancelled', $fresh, [
            'changes' => [
                'status' => ['from' => $beforeStatus, 'to' => 'active'],
            ],
        ], $ip);

        return $fresh;
    }
}
