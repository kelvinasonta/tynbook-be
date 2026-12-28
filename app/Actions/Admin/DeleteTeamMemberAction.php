<?php

namespace App\Actions\Admin;

use App\Models\TeamMember;
use App\Services\PublicTeamService;
use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteTeamMemberAction
{
    public function __construct(
        private readonly PublicTeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, TeamMember $member, ?string $ipAddress = null): void
    {
        if (filled($member->image_path)) {
            $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
            $disk->delete((string) $member->image_path);
        }

        $name = $member->name;
        $id = $member->id;
        $member->delete();

        $this->teamService->forgetCache();

        $this->audit->log(null, $admin, 'admin.team_member_deleted', null, [
            'team_member_id' => $id,
            'name' => $name,
        ], $ipAddress);
    }
}
