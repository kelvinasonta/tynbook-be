<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Announcement;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;

class CreateAnnouncementAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Announcement
    {
        $announcement = Announcement::create([
            'title' => trim($validated['title']),
            'body' => trim($validated['body']),
            'pinned' => (bool) ($validated['pinned'] ?? false),
            'author_id' => $actor->id,
            'published_at' => $validated['published_at'] ?? now(),
        ]);

        $this->audit->log($business, $actor, 'operations.announcement_created', $announcement, [
            'title' => $announcement->title,
            'pinned' => $announcement->pinned,
        ], $ipAddress);

        $this->notifications->notify(
            $business,
            'operations.announcement',
            "Announcement: {$announcement->title}",
            mb_substr(strip_tags($announcement->body), 0, 220),
            null,
            $actor->id,
            $announcement->pinned ? 'warning' : 'info',
            '/operations',
            'Announcement',
            $announcement->id,
            ['pinned' => $announcement->pinned]
        );

        $this->notifications->pulse($business, 'operations.announcement_created', [
            'announcement_id' => $announcement->id,
            'title' => $announcement->title,
            'pinned' => $announcement->pinned,
        ]);

        return $announcement;
    }
}
