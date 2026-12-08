<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\TeamService;

class UpdateMemberStatusAction
{
    public function __construct(
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, User $target, string $status, ?string $ip): string
    {
        if ($target->id === $business->owner_id) {
            abort(403, 'Cannot suspend the organization owner.');
        }

        if ($target->id === $actor->id) {
            abort(403, 'You cannot suspend yourself.');
        }

        abort_if(! $business->users()->where('users.id', $target->id)->exists(), 404, 'Member not found.');
        $this->teamService->guardMemberHierarchy($actor, $target, $business);

        $isSuspended = $status === 'suspended';

        $business->users()->updateExistingPivot($target->id, [
            'status' => $status,
            'suspended_at' => $isSuspended ? now() : null,
        ]);

        if ($isSuspended && $target->active_business_id === $business->id) {
            $fallbackOrgId = $target->businesses()
                ->wherePivot('status', '!=', 'suspended')
                ->where('businesses.id', '!=', $business->id)
                ->orderBy('businesses.id')
                ->value('businesses.id');
            $target->forceFill(['active_business_id' => $fallbackOrgId])->save();
        }

        $this->audit->log(
            $business,
            $actor,
            $isSuspended ? 'team.member_suspended' : 'team.member_reactivated',
            $target,
            ['email' => $target->email],
            $ip
        );

        return $status;
    }
}
