<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class RequestClosureAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): Business
    {
        if (trim($validated['confirm_business_name']) !== $business->name) {
            abort(422, "Confirmation name must exactly match '{$business->name}'.");
        }

        $beforeStatus = $business->status;
        $business->forceFill([
            'status' => 'pending_closure',
            'closure_requested_at' => now(),
            'closure_scheduled_for' => now()->addDays(30),
            'closure_reason' => $validated['reason'] ?? null,
            'closed_by' => $actor->id,
        ])->save();

        $fresh = $business->fresh();

        $this->audit->log($fresh, $actor, 'ownership.closure_requested', $fresh, [
            'changes' => [
                'status' => ['from' => $beforeStatus, 'to' => 'pending_closure'],
            ],
            'closure_scheduled_for' => $fresh->closure_scheduled_for?->toIso8601String(),
            'reason' => $fresh->closure_reason,
        ], $ip);

        return $fresh;
    }
}
