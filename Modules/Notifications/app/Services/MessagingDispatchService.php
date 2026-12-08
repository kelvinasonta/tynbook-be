<?php

namespace Modules\Notifications\Services;

use Modules\Shared\Services\Money;

use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Receipt;
use Modules\Notifications\Services\NotificationChannelFactory;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class MessagingDispatchService
{
    public const CHANNELS = ['email', 'whatsapp', 'sms'];

    public const EVENTS = [
        'invoice_delivery',
        'payment_reminder',
        'overdue_notice',
        'payment_confirmation',
        'receipt_delivery',
        'quote_delivery',
        'thank_you',
    ];

    public function __construct(
        private readonly NotificationChannelFactory $channels,
    ) {}

    /**
     * @return array{channels: array<string, bool>, events: array<string, bool>}
     */
    public static function defaultNotificationPreferences(): array
    {
        return [
            'channels' => [
                'email' => true,
                'whatsapp' => true,
                'sms' => true,
            ],
            'events' => [
                'invoice_delivery' => true,
                'payment_reminder' => true,
                'overdue_notice' => true,
                'payment_confirmation' => true,
                'receipt_delivery' => true,
                'quote_delivery' => true,
                'thank_you' => true,
            ],
        ];
    }

    /**
     * @return array{channels: array<string, bool>, events: array<string, bool>}
     */
    public static function resolveBusinessPreferences(Business $business): array
    {
        $defaults = self::defaultNotificationPreferences();
        $stored = is_array($business->notification_preferences) ? $business->notification_preferences : [];

        $channels = [];
        foreach (self::CHANNELS as $ch) {
            $channels[$ch] = array_key_exists($ch, $stored['channels'] ?? [])
                ? (bool) $stored['channels'][$ch]
                : $defaults['channels'][$ch];
        }

        $events = [];
        foreach (self::EVENTS as $ev) {
            $events[$ev] = array_key_exists($ev, $stored['events'] ?? [])
                ? (bool) $stored['events'][$ev]
                : $defaults['events'][$ev];
        }

        return [
            'channels' => $channels,
            'events' => $events,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $prefs
     * @return array{opt_out: bool, channels: array<string, bool>, preferred_channel: ?string}
     */
    public static function normalizeCustomerPreferences(?array $prefs): array
    {
        $prefs = is_array($prefs) ? $prefs : [];
        $rawChannels = is_array($prefs['channels'] ?? null) ? $prefs['channels'] : [];

        $channels = [];
        foreach (self::CHANNELS as $ch) {
            if (array_key_exists($ch, $rawChannels)) {
                $channels[$ch] = (bool) $rawChannels[$ch];
            } elseif (array_key_exists("{$ch}_opt_out", $prefs)) {
                $channels[$ch] = ! (bool) $prefs["{$ch}_opt_out"];
            } elseif (array_key_exists($ch, $prefs) && is_bool($prefs[$ch])) {
                $channels[$ch] = $prefs[$ch];
            } else {
                $channels[$ch] = true;
            }
        }

        $preferred = isset($prefs['preferred_channel']) && in_array($prefs['preferred_channel'], self::CHANNELS, true)
            ? (string) $prefs['preferred_channel']
            : null;

        return [
            'opt_out' => (bool) ($prefs['opt_out'] ?? false),
            'channels' => $channels,
            'preferred_channel' => $preferred,
        ];
    }

    public static function isEventEnabledForOrg(Business $business, string $eventType): bool
    {
        $prefs = self::resolveBusinessPreferences($business);

        return $prefs['events'][$eventType] ?? true;
    }

    public static function isChannelEnabledForOrg(Business $business, string $channel, string $eventType): bool
    {
        $prefs = self::resolveBusinessPreferences($business);

        if (! ($prefs['events'][$eventType] ?? true)) {
            return false;
        }

        return $prefs['channels'][$channel] ?? true;
    }

    public static function isChannelAllowedForCustomer(?Customer $customer, string $channel, string $eventType): bool
    {
        if (! $customer) {
            return true;
        }

        $raw = is_array($customer->communication_preferences) ? $customer->communication_preferences : [];
        $normalized = self::normalizeCustomerPreferences($raw);

        if ($normalized['opt_out']) {
            return false;
        }

        if (! ($normalized['channels'][$channel] ?? true)) {
            return false;
        }

        if (is_array($raw['events'] ?? null) && array_key_exists($eventType, $raw['events'])) {
            return (bool) $raw['events'][$eventType];
        }

        return true;
    }

    /**
     * Dispatch a multi-channel notification event with org/customer preference checks and idempotency.
     *
     * @param  list<string>  $channels
     * @param  array<string, mixed>  $options
     * @return array<string, array<string, mixed>>
     */
    public function dispatchEvent(
        Business $business,
        Invoice $invoice,
        string $eventType,
        array $channels,
        string $frontendUrl,
        array $options = []
    ): array {
        $invoice->loadMissing(['customer', 'business']);
        $frontendUrl = rtrim($frontendUrl, '/');
        $paymentLink = "{$frontendUrl}/i/{$invoice->public_token}";
        $useQueue = (bool) ($options['queue'] ?? true);
        $scope = (string) ($options['unique_scope'] ?? now()->toDateString());
        $results = [];

        $uniqueChannels = array_values(array_unique(array_map('strval', $channels)));

        if (! self::isEventEnabledForOrg($business, $eventType)) {
            foreach ($uniqueChannels as $channel) {
                $results[$channel] = [
                    'status' => 'skipped',
                    'reason' => "Event '{$eventType}' is disabled in organization notification preferences.",
                ];
            }

            return $results;
        }

        foreach ($uniqueChannels as $channel) {
            if (! in_array($channel, self::CHANNELS, true)) {
                $results[$channel] = [
                    'status' => 'skipped',
                    'reason' => "Unsupported notification channel: {$channel}.",
                ];
                continue;
            }

            if (! self::isChannelEnabledForOrg($business, $channel, $eventType)) {
                $results[$channel] = [
                    'status' => 'skipped',
                    'reason' => "Channel '{$channel}' is disabled in organization notification preferences.",
                ];
                continue;
            }

            if (! self::isChannelAllowedForCustomer($invoice->customer, $channel, $eventType)) {
                $results[$channel] = [
                    'status' => 'skipped',
                    'reason' => 'Customer opted out of this communication channel.',
                ];
                continue;
            }

            $idempotencyKey = sha1("{$business->id}|{$invoice->id}|{$eventType}|{$channel}|{$scope}");

            $existing = ChaserLog::where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing && in_array($existing->status, [
                ChaserLog::STATUS_QUEUED,
                ChaserLog::STATUS_SENT,
                ChaserLog::STATUS_LOGGED,
            ], true)) {
                $results[$channel] = [
                    'status' => 'skipped',
                    'reason' => 'Notification already queued or delivered for this idempotency scope.',
                    'log_id' => $existing->id,
                    'existing_status' => $existing->status,
                    'idempotency_key' => $idempotencyKey,
                ];
                continue;
            }

            $recipient = $this->resolveRecipient($invoice, $channel, $options);
            $rawMessage = $options['messages'][$channel]
                ?? $options['message']
                ?? $this->defaultMessageForEvent($business, $invoice, $eventType, $frontendUrl, $options);
            $renderedMessage = $this->renderVariables((string) $rawMessage, $business, $invoice, $frontendUrl, $options);
            $safeMetadata = $this->extractSafeMetadata($options);

            $receiptId = $options['receipt_id']
                ?? (($options['receipt'] ?? null) instanceof Receipt ? $options['receipt']->id : null);

            if ($existing) {
                $existing->update([
                    'customer_id' => $invoice->customer_id,
                    'chaser_rule_id' => $options['chaser_rule_id'] ?? $existing->chaser_rule_id,
                    'receipt_id' => $receiptId ?? $existing->receipt_id,
                    'recipient' => $recipient,
                    'message_preview' => Str::limit($renderedMessage, 1000, ''),
                    'status' => ChaserLog::STATUS_QUEUED,
                    'error_message' => null,
                    'metadata' => $safeMetadata !== [] ? $safeMetadata : $existing->metadata,
                    'next_retry_at' => null,
                    'sent_at' => now(),
                ]);
                $log = $existing->fresh();
            } else {
                $log = ChaserLog::create([
                    'business_id' => $business->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer_id,
                    'chaser_rule_id' => $options['chaser_rule_id'] ?? null,
                    'receipt_id' => $receiptId,
                    'channel' => $channel,
                    'event_type' => $eventType,
                    'idempotency_key' => $idempotencyKey,
                    'recipient' => $recipient,
                    'message_preview' => Str::limit($renderedMessage, 1000, ''),
                    'status' => ChaserLog::STATUS_QUEUED,
                    'metadata' => $safeMetadata !== [] ? $safeMetadata : null,
                    'attempts' => 0,
                    'sent_at' => now(),
                ]);
            }

            if ($useQueue) {
                try {
                    SendChaserNotificationJob::dispatch($log->id, $frontendUrl);
                } catch (Throwable) {
                    // When QUEUE_CONNECTION=sync throws on a transient 5xx, SendChaserNotificationJob
                    // already persisted the sanitized error_message and next_retry_at on the log.
                }
                $log = $log->fresh();
            } else {
                $log = $this->deliverSynchronously($log, $invoice, $paymentLink, $options);
            }

            $results[$channel] = [
                'status' => $log->status,
                'log_id' => $log->id,
                'idempotency_key' => $idempotencyKey,
                'provider' => $log->provider,
                'provider_message_id' => $log->provider_message_id,
                'error_message' => $log->error_message,
                'next_retry_at' => $log->next_retry_at?->toIso8601String(),
            ];
        }

        return $results;
    }

    public function retryLog(ChaserLog $log, string $frontendUrl): ChaserLog
    {
        $log->loadMissing(['invoice.customer', 'invoice.business', 'receipt', 'rule']);

        if (in_array($log->status, [ChaserLog::STATUS_SENT, ChaserLog::STATUS_LOGGED], true)) {
            throw new InvalidArgumentException('Delivered notifications cannot be retried.');
        }

        if (! $log->invoice) {
            throw new InvalidArgumentException('Cannot retry notification without an associated invoice.');
        }

        $recipient = trim((string) $log->recipient);
        if ($recipient === '') {
            $recipient = $this->resolveRecipient($log->invoice, $log->channel, []);
        }

        $log->update([
            'recipient' => $recipient,
            'status' => ChaserLog::STATUS_QUEUED,
            'error_message' => null,
            'next_retry_at' => null,
        ]);

        try {
            SendChaserNotificationJob::dispatch($log->id, rtrim($frontendUrl, '/'));
        } catch (Throwable) {
            // Sync queue transient error already captured on the log by SendChaserNotificationJob.
        }

        return $log->fresh(['invoice:id,invoice_number,net_payable_kobo,paid_kobo', 'customer:id,name,company_name', 'rule:id,name']);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function deliverSynchronously(ChaserLog $log, Invoice $invoice, string $paymentLink, array $options): ChaserLog
    {
        $log->increment('attempts');

        try {
            $adapter = $this->channels->forChannel($log->channel);
            $result = $adapter->send($invoice, (string) $log->recipient, (string) $log->message_preview, $paymentLink, $options);

            $log->update([
                'status' => $result->status,
                'provider' => $result->provider,
                'provider_message_id' => $result->providerMessageId,
                'error_message' => $result->errorMessage
                    ? $this->sanitizeError($result->errorMessage, $invoice->business)
                    : null,
                'sent_at' => $result->success ? now() : $log->sent_at,
                'next_retry_at' => null,
            ]);
        } catch (Throwable $e) {
            $log->update([
                'status' => ChaserLog::STATUS_FAILED,
                'error_message' => $this->sanitizeError($e->getMessage(), $invoice->business),
                'next_retry_at' => null,
            ]);
        }

        return $log->fresh();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveRecipient(Invoice $invoice, string $channel, array $options): string
    {
        if ($channel === 'email') {
            return trim((string) ($options['recipient_email'] ?? $options['recipient'] ?? $invoice->customer?->email ?? ''));
        }

        return trim((string) (
            $options['recipient_phone']
            ?? $options['recipient']
            ?? ($invoice->customer?->whatsappDigits() ?: $invoice->customer?->phone ?? '')
        ));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function defaultMessageForEvent(
        Business $business,
        Invoice $invoice,
        string $eventType,
        string $frontendUrl,
        array $options
    ): string {
        $receipt = ($options['receipt'] ?? null) instanceof Receipt ? $options['receipt'] : null;
        $receiptUrl = $receipt ? "{$frontendUrl}/r/{$receipt->public_token}" : "{$frontendUrl}/i/{$invoice->public_token}";

        return match ($eventType) {
            'invoice_delivery' => 'Hello {{customer_name}}, please find invoice {{invoice_number}} ({{amount_due}}) from {{business_name}}, due {{due_date}}. View & pay: {{payment_link}}',
            'quote_delivery' => 'Hello {{customer_name}}, please review quotation {{invoice_number}} ({{amount_due}}) from {{business_name}}: {{payment_link}}',
            'overdue_notice' => 'Reminder from {{business_name}}: Invoice {{invoice_number}} ({{amount_due}}) due on {{due_date}} is overdue. Pay or upload transfer proof: {{payment_link}}',
            'payment_confirmation', 'receipt_delivery', 'thank_you' => $receipt
                ? "Thank you {{customer_name}}! Your payment for invoice {{invoice_number}} has been confirmed by {{business_name}}. View receipt {$receipt->receipt_number}: {$receiptUrl}"
                : 'Thank you {{customer_name}}! Your payment for invoice {{invoice_number}} has been confirmed by {{business_name}}. View details: {{payment_link}}',
            default => 'Hello {{customer_name}}, friendly reminder from {{business_name}} regarding invoice {{invoice_number}} ({{amount_due}}), due {{due_date}}. Pay here: {{payment_link}}',
        };
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function renderVariables(
        string $template,
        Business $business,
        Invoice $invoice,
        string $frontendUrl,
        array $options
    ): string {
        $receipt = ($options['receipt'] ?? null) instanceof Receipt ? $options['receipt'] : null;
        $paymentLink = "{$frontendUrl}/i/{$invoice->public_token}";
        $receiptLink = $receipt ? "{$frontendUrl}/r/{$receipt->public_token}" : $paymentLink;

        $replacements = [
            '{{customer_name}}' => (string) ($invoice->customer?->name ?: 'Customer'),
            '{{company_name}}' => (string) ($invoice->customer?->company_name ?: $invoice->customer?->name ?: 'Customer'),
            '{{business_name}}' => (string) $business->name,
            '{{invoice_number}}' => (string) $invoice->invoice_number,
            '{{receipt_number}}' => (string) ($receipt?->receipt_number ?? ''),
            '{{amount_due}}' => Money::formatNaira($invoice->balance_kobo),
            '{{amount}}' => Money::formatNaira($receipt ? $receipt->amount_paid_kobo : $invoice->net_payable_kobo),
            '{{due_date}}' => $invoice->due_date?->format('d M Y') ?? '—',
            '{{payment_link}}' => $paymentLink,
            '{{receipt_link}}' => $receiptLink,
        ];

        return strtr($template, $replacements);
    }

    /**
     * Extract JSON-safe metadata for queued job execution (excludes binary attachments).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function extractSafeMetadata(array $options): array
    {
        $allowedKeys = [
            'template_name',
            'template_language',
            'template_params',
            'subject',
            'safe_html',
            'attachment_name',
            'receipt_url',
            'attach_pdf',
            'unique_scope',
        ];

        $meta = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $options) && $options[$key] !== null) {
                $meta[$key] = $options[$key];
            }
        }

        if (isset($options['attachment_bytes']) && ! array_key_exists('attach_pdf', $meta)) {
            $meta['attach_pdf'] = true;
        }

        return $meta;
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
