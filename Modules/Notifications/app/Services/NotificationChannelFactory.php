<?php

namespace Modules\Notifications\Services;

use InvalidArgumentException;

class NotificationChannelFactory
{
    public function __construct(
        private readonly WhatsAppCloudAdapter $whatsapp,
        private readonly TermiiSmsAdapter $termii,
        private readonly EmailChaserAdapter $email,
    ) {}

    public function forChannel(string $channel): NotificationChannel
    {
        return match ($channel) {
            'whatsapp' => $this->whatsapp,
            'sms' => $this->termii,
            'email' => $this->email,
            default => throw new InvalidArgumentException("Unsupported notification channel: {$channel}"),
        };
    }
}
