<?php

namespace Modules\Notifications\Jobs;

use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Services\NotificationChannelFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendChaserNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $chaserLogId,
        public readonly string $frontendBaseUrl,
    ) {}

    /**
     * Exponential retry backoff in seconds.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(NotificationChannelFactory $factory): void
    {
        $claimed = DB::transaction(function (): bool {
            $log = ChaserLog::where('id', $this->chaserLogId)->lockForUpdate()->first();
            if (! $log || ! $log->invoice_id) {
                return false;
            }

            if (in_array($log->status, [ChaserLog::STATUS_SENT, ChaserLog::STATUS_LOGGED], true)) {
                return false;
            }

            $log->increment('attempts');

            return true;
        });

        if (! $claimed) {
            return;
        }

        $log = ChaserLog::with([
            'invoice.customer',
            'invoice.business',
            'receipt.payment',
            'receipt.template',
            'rule',
        ])->find($this->chaserLogId);

        if (! $log || ! $log->invoice) {
            return;
        }

        // Re-verify invoice state right before dispatching payment/overdue chasers
        // so settled, voided, disputed, or paused invoices are never spammed after queueing/backoff.
        $isPaymentChaser = $log->receipt_id === null
            && in_array($log->event_type, ['payment_reminder', 'overdue_notice'], true);

        if ($isPaymentChaser) {
            $inv = $log->invoice;
            if (
                $inv->balance_kobo <= 0
                || $inv->is_disputed
                || $inv->chaser_paused
                || in_array($inv->status, [\Modules\Invoicing\Models\Invoice::STATUS_PAID, \Modules\Invoicing\Models\Invoice::STATUS_VOID], true)
            ) {
                $log->update([
                    'status' => ChaserLog::STATUS_LOGGED,
                    'error_message' => 'Skipped dispatch: invoice was paid, voided, disputed, or paused before delivery.',
                    'next_retry_at' => null,
                ]);

                return;
            }
        }

        if (trim((string) $log->recipient) === '') {
            $log->update([
                'status' => ChaserLog::STATUS_FAILED,
                'error_message' => 'Missing recipient contact for channel '.$log->channel.'.',
                'next_retry_at' => null,
            ]);

            return;
        }

        $paymentLink = rtrim($this->frontendBaseUrl, '/').'/i/'.$log->invoice->public_token;
        $options = $this->buildAdapterOptions($log);

        try {
            $adapter = $factory->forChannel($log->channel);
            $result = $adapter->send(
                $log->invoice,
                (string) $log->recipient,
                (string) $log->message_preview,
                $paymentLink,
                $options
            );

            $log->update([
                'status' => $result->status,
                'delivery_status' => $result->success ? ($result->status === ChaserLog::STATUS_LOGGED ? 'logged' : 'sent') : 'failed',
                'provider' => $result->provider,
                'provider_message_id' => $result->providerMessageId,
                'wamid' => $log->channel === 'whatsapp' ? $result->providerMessageId : $log->wamid,
                'error_message' => $result->errorMessage
                    ? $this->sanitizeError($result->errorMessage, $log->invoice->business)
                    : null,
                'sent_at' => $result->success ? now() : $log->sent_at,
                'next_retry_at' => null,
            ]);

            if ($result->success && $log->receipt) {
                $col = match ($log->channel) {
                    'email' => 'email_sent_at',
                    'whatsapp' => 'whatsapp_sent_at',
                    'sms' => 'sms_sent_at',
                    default => null,
                };
                if ($col !== null && $log->receipt->{$col} === null) {
                    $log->receipt->forceFill([$col => now()])->save();
                }
            }
        } catch (Throwable $e) {
            $attempt = max(1, (int) $log->attempts);
            $backoffs = $this->backoff();
            $delaySeconds = $backoffs[min(count($backoffs) - 1, $attempt - 1)];
            $isFinalAttempt = $attempt >= $this->tries;

            $log->update([
                'status' => $isFinalAttempt ? ChaserLog::STATUS_FAILED : ChaserLog::STATUS_QUEUED,
                'error_message' => $this->sanitizeError($e->getMessage(), $log->invoice->business),
                'next_retry_at' => $isFinalAttempt ? null : now()->addSeconds($delaySeconds),
            ]);

            throw $e;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $log = ChaserLog::with('invoice.business')->find($this->chaserLogId);
        if (! $log) {
            return;
        }

        if (in_array($log->status, [ChaserLog::STATUS_SENT, ChaserLog::STATUS_LOGGED], true)) {
            return;
        }

        $message = $exception
            ? $this->sanitizeError($exception->getMessage(), $log->invoice?->business)
            : 'Notification dispatch failed after retries.';

        $log->update([
            'status' => ChaserLog::STATUS_FAILED,
            'error_message' => $message,
            'next_retry_at' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAdapterOptions(ChaserLog $log): array
    {
        $metadata = is_array($log->metadata) ? $log->metadata : [];
        $options = $metadata;
        $options['chaser_log_id'] = $log->id;

        if ($log->event_type) {
            $options['event_type'] = $log->event_type;
        }

        if ($log->receipt) {
            $options['receipt'] = $log->receipt;
        }

        if ($log->rule && empty($options['template_name']) && ! empty($log->rule->whatsapp_template_name)) {
            $options['template_name'] = $log->rule->whatsapp_template_name;
            $options['template_language'] = $log->rule->whatsapp_template_language ?: 'en';
        }

        return $options;
    }

    private function sanitizeError(string $message, ?Business $business): string
    {
        $secrets = array_filter([
            $business?->whatsapp_token,
            $business?->termii_api_key,
            config('services.whatsapp.token'),
            config('services.termii.api_key'),
        ], fn ($s) => is_string($s) && $s !== '');

        $cleaned = $message;
        if ($secrets !== []) {
            $cleaned = str_replace($secrets, '[REDACTED]', $cleaned);
        }

        return Str::limit($cleaned !== '' ? $cleaned : 'Notification dispatch failed.', 500);
    }
}
