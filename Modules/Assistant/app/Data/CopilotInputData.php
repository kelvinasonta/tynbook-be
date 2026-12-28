<?php

namespace Modules\Assistant\Data;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

readonly class CopilotInputData
{
    public function __construct(
        public string $channel,
        public string $channelIdentifier,
        public User $user,
        public Business $business,
        public ?string $text = null,
        public ?string $actionId = null,
        public ?string $phone = null,
        public ?string $phoneNumberId = null,
        public ?string $ipAddress = null,
        public string $sourceType = 'text',
        public ?string $actionLabel = null,
        public ?string $currentPage = null,
    ) {}
}
