<?php

namespace Modules\Notifications\Jobs;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Models\WhatsAppWebhookEvent;
use Modules\Notifications\Services\WhatsAppInboundRouter;
use Throwable;

class ProcessWhatsAppWebhookJob implements ShouldQueueAfterCommit
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 90];

    /**
     * @param  array<string, mixed>  $message
     */
    public function __construct(
        public readonly ?string $phoneNumberId,
        public readonly array $message,
        public readonly ?int $webhookEventId = null,
    ) {}

    public function handle(WhatsAppInboundRouter $router): void
    {
        try {
            $router->routeInboundMessage($this->phoneNumberId, $this->message);

            if ($this->webhookEventId !== null) {
                WhatsAppWebhookEvent::where('id', $this->webhookEventId)->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                ]);
            }
        } catch (Throwable $e) {
            if ($this->webhookEventId !== null) {
                WhatsAppWebhookEvent::where('id', $this->webhookEventId)->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                ]);
            }

            throw $e;
        }
    }
}
