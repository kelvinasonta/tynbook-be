<?php

namespace App\Actions\Admin;

use Modules\Workspace\Models\PlatformAnnouncement;

class ToggleAnnouncementAction
{
    public function execute(PlatformAnnouncement $announcement, bool $hasExplicitFlag, ?bool $isActive): PlatformAnnouncement
    {
        $next = $hasExplicitFlag && $isActive !== null
            ? $isActive
            : ! $announcement->is_active;

        $announcement->update(['is_active' => $next]);

        return $announcement->fresh();
    }

    public function delete(PlatformAnnouncement $announcement): void
    {
        $announcement->delete();
    }
}
