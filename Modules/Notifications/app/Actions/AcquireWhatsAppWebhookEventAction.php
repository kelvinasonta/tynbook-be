<?php

namespace Modules\Notifications\Actions;

use Illuminate\Database\QueryException;
use Modules\Notifications\Models\WhatsAppWebhookEvent;

class AcquireWhatsAppWebhookEventAction
{
    /**
     * Acquire idempotency lock via unique (wamid, event_type) constraint.
     *
     * @param  array<string, mixed>  $payload
     */
    public function execute(string $wamid, string $eventType, ?string $phoneNumberId, array $payload): ?WhatsAppWebhookEvent
    {
        $payloadHash = hash('sha256', (string) json_encode($payload));

        try {
            return WhatsAppWebhookEvent::create([
                'wamid' => mb_substr($wamid, 0, 128),
                'event_type' => $eventType,
                'phone_number_id' => $phoneNumberId,
                'payload_hash' => $payloadHash,
                'status' => 'received',
                'created_at' => now(),
            ]);
        } catch (QueryException) {
            return null;
        }
    }
}
