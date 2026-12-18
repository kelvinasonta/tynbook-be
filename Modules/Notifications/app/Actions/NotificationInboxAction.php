<?php

namespace Modules\Notifications\Actions;

use Modules\Shared\Models\Tenant\InAppNotification;
use Modules\Workspace\Models\Business;

class NotificationInboxAction
{
    /**
     * @return array<string, mixed>
     */
    public function listForUser(Business $business, int $userId): array
    {
        $base = InAppNotification::where(function ($q) use ($userId): void {
            $q->where('user_id', $userId)->orWhereNull('user_id');
        });

        $notifications = (clone $base)
            ->latest('id')
            ->limit(40)
            ->get();

        $unreadCount = (clone $base)
            ->whereNull('read_at')
            ->count();

        return [
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
            'reverb' => [
                'driver' => config('broadcasting.default'),
                'channel_business' => "business.{$business->id}",
                'channel_user' => "user.{$userId}",
            ],
        ];
    }

    public function markRead(int $notificationId, int $userId): InAppNotification
    {
        $notification = InAppNotification::whereKey($notificationId)
            ->where(function ($q) use ($userId): void {
                $q->where('user_id', $userId)->orWhereNull('user_id');
            })
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return $notification->fresh();
    }

    public function markAllRead(int $userId): int
    {
        return InAppNotification::where(function ($q) use ($userId): void {
            $q->where('user_id', $userId)->orWhereNull('user_id');
        })->whereNull('read_at')->update(['read_at' => now()]);
    }
}
