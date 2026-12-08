<?php

namespace Modules\Notifications\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InAppNotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $notificationPayload
     */
    public function __construct(
        public readonly int $businessId,
        public readonly ?int $userId,
        public readonly array $notificationPayload,
        public readonly ?string $businessUuid = null,
        public readonly ?string $userUuid = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel("business.{$this->businessId}"),
        ];

        if ($this->businessUuid) {
            $channels[] = new PrivateChannel("business.{$this->businessUuid}");
        }

        if ($this->userId !== null) {
            $channels[] = new PrivateChannel("user.{$this->userId}");
        }

        if ($this->userUuid) {
            $channels[] = new PrivateChannel("user.{$this->userUuid}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'business_id' => $this->businessId,
            'notification' => $this->notificationPayload,
        ];
    }
}
