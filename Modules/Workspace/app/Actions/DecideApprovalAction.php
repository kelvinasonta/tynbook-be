<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;

class DecideApprovalAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $workflows,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(Business $business, User $actor, int $id, array $validated, ?string $ip): array
    {
        $updated = $this->workflows->decideStep(
            $business,
            $id,
            $actor,
            $validated['decision'],
            $validated['decision_note'] ?? null,
            $ip
        );

        return $this->workflows->enrichRequests($business, $actor, collect([$updated]))->first();
    }
}
