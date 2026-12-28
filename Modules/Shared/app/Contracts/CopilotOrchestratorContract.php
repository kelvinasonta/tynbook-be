<?php

namespace Modules\Shared\Contracts;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

interface CopilotOrchestratorContract
{
    /**
     * Handle an inbound natural-language or interactive-action prompt for a user & workspace.
     *
     * @return array{
     *   text: string,
     *   buttons: list<array{id: string, title: string}>,
     *   list_items: list<array{id: string, title: string, description?: string}>,
     *   list_title: ?string,
     *   structured_payload: array<string, mixed>|null,
     *   session_uuid: string,
     *   skill_used: string
     * }
     */
    public function handleText(
        Business $business,
        User $user,
        string $text,
        string $channel = 'whatsapp',
        ?string $sessionUuid = null,
        ?string $ipAddress = null,
        ?string $channelIdentifier = null,
        ?string $actionId = null,
        ?string $phone = null,
        ?string $phoneNumberId = null,
        string $sourceType = 'text',
    ): array;
}
