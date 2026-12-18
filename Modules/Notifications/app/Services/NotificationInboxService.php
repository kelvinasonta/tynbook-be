<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Actions\NotificationInboxAction;
use Modules\Shared\Models\Tenant\InAppNotification;
use Modules\Workspace\Models\Business;

class NotificationInboxService
{
    public function __construct(
        private readonly NotificationInboxAction $inboxAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForUser(Business $business, int $userId): array
    {
        return $this->inboxAction->listForUser($business, $userId);
    }

    public function markRead(int $notificationId, int $userId): InAppNotification
    {
        return $this->inboxAction->markRead($notificationId, $userId);
    }

    public function markAllRead(int $userId): int
    {
        return $this->inboxAction->markAllRead($userId);
    }
}
