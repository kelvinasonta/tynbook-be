<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Invoicing\Services\ChaserQueryService;

class UpdateChaserChannelSettingsAction
{
    public function __construct(
        private readonly ChaserQueryService $chaserQuery,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(
        Business $business,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): array {
        $updates = [];

        if (! empty($validated['clear_whatsapp_token'])) {
            $updates['whatsapp_token'] = null;
        } elseif (array_key_exists('whatsapp_token', $validated) && trim((string) $validated['whatsapp_token']) !== '') {
            $updates['whatsapp_token'] = trim((string) $validated['whatsapp_token']);
        }

        if (! empty($validated['clear_termii_key'])) {
            $updates['termii_api_key'] = null;
        } elseif (array_key_exists('termii_api_key', $validated) && trim((string) $validated['termii_api_key']) !== '') {
            $updates['termii_api_key'] = trim((string) $validated['termii_api_key']);
        }

        if (array_key_exists('whatsapp_phone_number_id', $validated)) {
            $updates['whatsapp_phone_number_id'] = $validated['whatsapp_phone_number_id'] !== null
                ? (trim((string) $validated['whatsapp_phone_number_id']) ?: null)
                : null;
        }

        if (array_key_exists('whatsapp_api_version', $validated)) {
            $updates['whatsapp_api_version'] = trim((string) $validated['whatsapp_api_version']) ?: 'v20.0';
        }

        if (array_key_exists('whatsapp_template_namespace', $validated)) {
            $updates['whatsapp_template_namespace'] = $validated['whatsapp_template_namespace'] !== null
                ? (trim((string) $validated['whatsapp_template_namespace']) ?: null)
                : null;
        }

        if (array_key_exists('termii_sender_id', $validated)) {
            $updates['termii_sender_id'] = $validated['termii_sender_id'] !== null
                ? (trim((string) $validated['termii_sender_id']) ?: null)
                : null;
        }

        if (array_key_exists('termii_channel', $validated)) {
            $updates['termii_channel'] = trim((string) $validated['termii_channel']) ?: 'generic';
        }

        if (array_key_exists('notification_preferences', $validated)) {
            $current = MessagingDispatchService::resolveBusinessPreferences($business);
            $incoming = is_array($validated['notification_preferences']) ? $validated['notification_preferences'] : [];

            $mergedChannels = $current['channels'];
            foreach (MessagingDispatchService::CHANNELS as $ch) {
                if (array_key_exists($ch, $incoming['channels'] ?? [])) {
                    $mergedChannels[$ch] = (bool) $incoming['channels'][$ch];
                }
            }

            $mergedEvents = $current['events'];
            foreach (MessagingDispatchService::EVENTS as $ev) {
                if (array_key_exists($ev, $incoming['events'] ?? [])) {
                    $mergedEvents[$ev] = (bool) $incoming['events'][$ev];
                }
            }

            $updates['notification_preferences'] = [
                'channels' => $mergedChannels,
                'events' => $mergedEvents,
            ];
        }

        if ($updates !== []) {
            $business->update($updates);
        }

        $fresh = $business->fresh();
        $payload = $this->chaserQuery->formatChannelSettings($fresh);

        $this->audit->log($fresh, $actor, 'messaging.settings_updated', $fresh, [
            'has_whatsapp_credentials' => $fresh->has_whatsapp_credentials,
            'has_termii_credentials' => $fresh->has_termii_credentials,
            'whatsapp_phone_number_id' => $fresh->whatsapp_phone_number_id,
            'whatsapp_api_version' => $fresh->whatsapp_api_version,
            'termii_sender_id' => $fresh->termii_sender_id,
            'termii_channel' => $fresh->termii_channel,
            'whatsapp_token_updated' => array_key_exists('whatsapp_token', $updates),
            'termii_api_key_updated' => array_key_exists('termii_api_key', $updates),
            'notification_preferences' => $payload['notification_preferences'],
        ], $ipAddress);

        return $payload;
    }
}
