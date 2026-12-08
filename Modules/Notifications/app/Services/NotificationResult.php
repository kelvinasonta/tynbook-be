<?php

namespace Modules\Notifications\Services;

readonly class NotificationResult
{
    public function __construct(
        public bool $success,
        public string $provider,
        public string $status,
        public ?string $providerMessageId = null,
        public ?string $errorMessage = null,
    ) {}
}
