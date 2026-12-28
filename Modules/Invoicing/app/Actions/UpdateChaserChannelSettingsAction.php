<?php

namespace Modules\Invoicing\Actions;

use Modules\Invoicing\Services\ChaserQueryService;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;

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

        if (array_key_exists('whatsapp_mode', $validated) && $validated['whatsapp_mode'] !== null) {
            $updates['whatsapp_mode'] = (string) $validated['whatsapp_mode'];
        }

        if (! empty($validated['clear_whatsapp_token'])) {
            $updates['whatsapp_token'] = null;
        } elseif (array_key_exists('whatsapp_token', $validated) && trim((string) $validated['whatsapp_token']) !== '') {
            $updates['whatsapp_token'] = trim((string) $validated['whatsapp_token']);
        }

        if (! empty($validated['clear_whatsapp_app_secret'])) {
            $updates['whatsapp_app_secret'] = null;
        } elseif (array_key_exists('whatsapp_app_secret', $validated) && trim((string) $validated['whatsapp_app_secret']) !== '') {
            $updates['whatsapp_app_secret'] = trim((string) $validated['whatsapp_app_secret']);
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

        if (array_key_exists('owner_daily_brief_enabled', $validated) && $validated['owner_daily_brief_enabled'] !== null) {
            $updates['owner_daily_brief_enabled'] = (bool) $validated['owner_daily_brief_enabled'];
        }

        if (array_key_exists('owner_daily_brief_hour', $validated) && $validated['owner_daily_brief_hour'] !== null) {
            $updates['owner_daily_brief_hour'] = (int) $validated['owner_daily_brief_hour'];
        }

        if (array_key_exists('owner_daily_brief_timezone', $validated) && $validated['owner_daily_brief_timezone'] !== null) {
            $updates['owner_daily_brief_timezone'] = trim((string) $validated['owner_daily_brief_timezone']) ?: 'Africa/Lagos';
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
        $this->syncCustomPhoneRoute($fresh);
        $payload = $this->chaserQuery->formatChannelSettings($fresh);

        $this->audit->log($fresh, $actor, 'messaging.settings_updated', $fresh, [
            'whatsapp_mode' => $fresh->whatsapp_mode ?: 'auto',
            'has_whatsapp_credentials' => $fresh->has_whatsapp_credentials,
            'has_whatsapp_app_secret' => $fresh->has_whatsapp_app_secret,
            'has_termii_credentials' => $fresh->has_termii_credentials,
            'whatsapp_phone_number_id' => $fresh->whatsapp_phone_number_id,
            'whatsapp_api_version' => $fresh->whatsapp_api_version,
            'termii_sender_id' => $fresh->termii_sender_id,
            'termii_channel' => $fresh->termii_channel,
            'whatsapp_token_updated' => array_key_exists('whatsapp_token', $updates),
            'whatsapp_app_secret_updated' => array_key_exists('whatsapp_app_secret', $updates),
            'termii_api_key_updated' => array_key_exists('termii_api_key', $updates),
            'notification_preferences' => $payload['notification_preferences'],
        ], $ipAddress);

        return $payload;
    }

    private function syncCustomPhoneRoute(Business $business): void
    {
        $mode = (string) ($business->whatsapp_mode ?: 'auto');
        $phoneId = trim((string) ($business->whatsapp_phone_number_id ?? ''));
        $hasToken = trim((string) ($business->whatsapp_token ?? '')) !== '';

        if ($mode !== 'platform_default' && $hasToken && $phoneId !== '' && preg_match('/^\d+$/', $phoneId)) {
            WhatsAppPhoneRoute::where('business_id', $business->id)
                ->where('is_platform_default', false)
                ->where('phone_number_id', '!=', $phoneId)
                ->update(['is_active' => false]);

            WhatsAppPhoneRoute::updateOrCreate(
                ['phone_number_id' => $phoneId],
                [
                    'business_id' => $business->id,
                    'is_platform_default' => false,
                    'is_active' => true,
                ]
            );

            return;
        }

        WhatsAppPhoneRoute::where('business_id', $business->id)
            ->where('is_platform_default', false)
            ->update(['is_active' => false]);
    }
}
