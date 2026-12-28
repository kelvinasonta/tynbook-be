<?php

namespace Modules\Notifications\Jobs;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Actions\TriggerChaserWaterfallFallbackAction;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\WhatsAppOutboundDispatch;
use Modules\Notifications\Models\WhatsAppWebhookEvent;
use Modules\Shared\Support\SecurityHelpers;

class ProcessWhatsAppStatusJob implements ShouldQueueAfterCommit
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 90];

    /**
     * @param  array<string, mixed>  $statusPayload
     */
    public function __construct(
        public readonly ?string $phoneNumberId,
        public readonly array $statusPayload,
        public readonly ?int $webhookEventId = null,
    ) {}

    public function handle(?TriggerChaserWaterfallFallbackAction $waterfall = null): void
    {
        $waterfall ??= app(TriggerChaserWaterfallFallbackAction::class);
        $wamid = trim((string) ($this->statusPayload['id'] ?? ''));
        $rawStatus = strtolower(trim((string) ($this->statusPayload['status'] ?? '')));

        if ($wamid !== '' && in_array($rawStatus, ['sent', 'delivered', 'read', 'failed'], true)) {
            $eventAt = $this->parseTimestamp($this->statusPayload['timestamp'] ?? null);
            $dispatch = WhatsAppOutboundDispatch::where('wamid', $wamid)->first();

            if ($dispatch) {
                $updates = ['meta_status' => $rawStatus];

                if ($rawStatus === 'sent' && $dispatch->sent_at === null) {
                    $updates['sent_at'] = $eventAt;
                } elseif ($rawStatus === 'delivered') {
                    $updates['delivered_at'] = $eventAt;
                } elseif ($rawStatus === 'read') {
                    $updates['delivered_at'] = $dispatch->delivered_at ?? $eventAt;
                    $updates['read_at'] = $eventAt;
                } elseif ($rawStatus === 'failed') {
                    $firstError = is_array($this->statusPayload['errors'][0] ?? null)
                        ? $this->statusPayload['errors'][0]
                        : [];
                    $updates['failed_at'] = $eventAt;
                    $updates['failed_code'] = isset($firstError['code']) ? (string) $firstError['code'] : null;
                    $updates['failed_reason'] = isset($firstError['title'])
                        ? mb_substr((string) ($firstError['title'] . (isset($firstError['message']) ? ': ' . $firstError['message'] : '')), 0, 255)
                        : null;
                }

                $dispatch->update($updates);

                $log = $dispatch->chaser_log_id !== null
                    ? ChaserLog::find($dispatch->chaser_log_id)
                    : ChaserLog::where('wamid', $wamid)->orWhere('provider_message_id', $wamid)->first();

                if ($log) {
                    $meta = is_array($log->metadata) ? $log->metadata : [];
                    $meta['whatsapp_status'] = $rawStatus;
                    $meta["whatsapp_{$rawStatus}_at"] = $eventAt->toIso8601String();
                    if ($rawStatus === 'failed' && ! empty($updates['failed_code'])) {
                        $meta['whatsapp_failed_code'] = $updates['failed_code'];
                    }
                    $log->update([
                        'delivery_status' => $rawStatus,
                        'delivered_at' => $updates['delivered_at'] ?? $log->delivered_at,
                        'read_at' => $updates['read_at'] ?? $log->read_at,
                        'metadata' => $meta,
                        'error_message' => $rawStatus === 'failed'
                            ? ($updates['failed_reason'] ?? $log->error_message)
                            : $log->error_message,
                    ]);

                    if ($rawStatus === 'failed' && ($log->rule?->fallback_enabled ?? true)) {
                        $waterfall->execute($log->fresh(), SecurityHelpers::resolveTrustedFrontendUrl());
                    }
                }
            }
        }

        if ($this->webhookEventId !== null) {
            WhatsAppWebhookEvent::where('id', $this->webhookEventId)->update([
                'status' => 'processed',
                'processed_at' => now(),
            ]);
        }
    }

    private function parseTimestamp(mixed $timestamp): Carbon
    {
        if (is_numeric($timestamp)) {
            return Carbon::createFromTimestamp((int) $timestamp);
        }

        return now();
    }
}
