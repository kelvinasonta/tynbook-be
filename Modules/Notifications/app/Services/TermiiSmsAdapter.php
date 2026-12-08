<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\Invoice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class TermiiSmsAdapter implements NotificationChannel
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function send(Invoice $invoice, string $recipient, string $message, string $paymentLink, array $options = []): NotificationResult
    {
        $invoice->loadMissing(['customer', 'business']);
        $business = $invoice->business;

        $businessKey = trim((string) ($business?->termii_api_key ?? ''));
        $apiKey = $businessKey !== '' ? $businessKey : trim((string) config('services.termii.api_key'));
        $senderId = $businessKey !== ''
            ? (trim((string) ($business?->termii_sender_id ?: config('services.termii.sender_id', 'CollectNG'))) ?: 'CollectNG')
            : trim((string) config('services.termii.sender_id', 'CollectNG'));
        $rawChannel = trim((string) ($business?->termii_channel ?: config('services.termii.channel', 'generic')));
        $channel = in_array($rawChannel, ['generic', 'dnd', 'whatsapp'], true) ? $rawChannel : 'generic';
        $baseUrl = rtrim((string) config('services.termii.base_url', 'https://api.ng.termii.com'), '/');

        $to = $invoice->customer?->whatsappDigits() ?: $this->normalizeDigits($recipient);

        if ($apiKey === '') {
            Log::info('CollectNG Termii API key missing; SMS reminder logged only.', [
                'invoice_id' => $invoice->id,
                'business_id' => $invoice->business_id,
                'recipient' => $to,
            ]);

            return new NotificationResult(
                success: true,
                provider: 'termii_log',
                status: ChaserLog::STATUS_LOGGED,
            );
        }

        if ($to === '') {
            return new NotificationResult(
                success: false,
                provider: 'termii',
                status: ChaserLog::STATUS_FAILED,
                errorMessage: 'Customer phone number is missing.',
            );
        }

        $response = Http::acceptJson()
            ->timeout(15)
            ->post("{$baseUrl}/api/sms/send", [
                'to' => $to,
                'from' => $senderId,
                'sms' => $message,
                'type' => 'plain',
                'channel' => $channel,
                'api_key' => $apiKey,
            ]);

        if ($response->serverError()) {
            throw new RuntimeException('Termii SMS API server error: '.$response->status());
        }

        if ($response->failed()) {
            $rawErr = (string) ($response->json('message') ?? $response->body());
            $err = Str::limit(str_replace($apiKey, '[REDACTED]', $rawErr), 500);

            return new NotificationResult(
                success: false,
                provider: 'termii',
                status: ChaserLog::STATUS_FAILED,
                errorMessage: $err !== '' ? $err : 'Termii SMS API rejected the request.',
            );
        }

        return new NotificationResult(
            success: true,
            provider: 'termii',
            status: ChaserLog::STATUS_SENT,
            providerMessageId: $response->json('message_id') ?: $response->json('message_id_str'),
        );
    }

    private function normalizeDigits(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            return '234'.substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            return '234'.$digits;
        }

        return $digits;
    }
}
