<?php

namespace Modules\Notifications\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class BusinessActivityBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $businessId,
        public readonly string $eventType,
        public readonly array $payload = [],
        public readonly ?string $businessUuid = null,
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

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'business.activity';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'business_id' => $this->businessId,
            'event_type' => $this->eventType,
            'payload' => $this->payload,
            'timestamp' => now()->toIso8601String(),
        ];
    }
}
