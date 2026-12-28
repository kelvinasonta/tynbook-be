<?php

namespace App\Actions\Admin;

use App\Data\Admin\StoreAnnouncementData;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\PlatformAnnouncement;

class StoreAnnouncementAction
{
    public function execute(User $admin, StoreAnnouncementData $data): PlatformAnnouncement
    {
        return PlatformAnnouncement::create([
            'title' => $data->title,
            'body' => $data->body,
            'audience' => $data->audience,
            'severity' => $data->severity,
            'is_active' => $data->isActive,
            'published_at' => $data->publishedAt,
            'expires_at' => $data->expiresAt,
            'created_by' => $admin->id,
        ]);
    }
}
