<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Actions\AcquireWhatsAppWebhookEventAction;
use Modules\Notifications\Jobs\ProcessWhatsAppStatusJob;
use Modules\Notifications\Jobs\ProcessWhatsAppWebhookJob;

class WhatsAppWebhookService
{
    public function __construct(
        private readonly WhatsAppCredentialResolver $credentials,
        private readonly AcquireWhatsAppWebhookEventAction $acquireEvent,
    ) {}

    public function verifySubscription(string $mode, string $verifyToken, string $challenge): ?string
    {
        if ($mode !== 'subscribe' || $verifyToken === '' || $challenge === '') {
            return null;
        }

        $platform = $this->credentials->resolvePlatformWhatsApp();
        $candidates = array_values(array_unique(array_filter([
            $platform['verify_token'] ?? '',
            (string) config('services.whatsapp.verify_token', ''),
        ], fn (string $token): bool => $token !== '')));

        foreach ($candidates as $expectedToken) {
            if (hash_equals($expectedToken, $verifyToken)) {
                return $challenge;
            }
        }

        return null;
    }

    /**
     * Dispatch idempotent inbound message and status processing jobs.
     *
     * @param  array<int, mixed>  $entries
     */
    public function dispatchEntries(array $entries): void
    {
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $phoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? '')) ?: null;

                foreach ($value['messages'] ?? [] as $message) {
                    if (! is_array($message)) {
                        continue;
                    }
                    $wamid = trim((string) ($message['id'] ?? ''));
                    if ($wamid === '') {
                        continue;
                    }

                    $event = $this->acquireEvent->execute($wamid, 'message', $phoneNumberId, $message);
                    if (! $event) {
                        continue;
                    }

                    ProcessWhatsAppWebhookJob::dispatch($phoneNumberId, $message, $event->id)
                        ->onQueue('whatsapp-inbound');
                }

                foreach ($value['statuses'] ?? [] as $status) {
                    if (! is_array($status)) {
                        continue;
                    }
                    $wamid = trim((string) ($status['id'] ?? ''));
                    $state = strtolower(trim((string) ($status['status'] ?? '')));
                    if ($wamid === '' || $state === '') {
                        continue;
                    }

                    $statusKey = "{$wamid}:{$state}";
                    $event = $this->acquireEvent->execute($statusKey, 'status', $phoneNumberId, $status);
                    if (! $event) {
                        continue;
                    }

                    ProcessWhatsAppStatusJob::dispatch($phoneNumberId, $status, $event->id)
                        ->onQueue('whatsapp-status');
                }
            }
        }
    }
}
