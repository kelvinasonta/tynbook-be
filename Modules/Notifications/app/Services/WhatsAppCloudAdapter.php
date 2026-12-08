<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\Invoice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsAppCloudAdapter implements NotificationChannel
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function send(Invoice $invoice, string $recipient, string $message, string $paymentLink, array $options = []): NotificationResult
    {
        $invoice->loadMissing(['customer', 'business']);
        $business = $invoice->business;

        $businessToken = trim((string) ($business?->whatsapp_token ?? ''));
        $businessPhoneId = trim((string) ($business?->whatsapp_phone_number_id ?? ''));

        if ($businessToken !== '') {
            $token = $businessToken;
            $phoneNumberId = $businessPhoneId !== '' ? $businessPhoneId : trim((string) config('services.whatsapp.phone_number_id'));
        } elseif ($businessPhoneId === '') {
            $token = trim((string) config('services.whatsapp.token'));
            $phoneNumberId = trim((string) config('services.whatsapp.phone_number_id'));
        } else {
            // Prevent using platform credentials against an arbitrary tenant phone_number_id
            $token = '';
            $phoneNumberId = $businessPhoneId;
        }

        $rawVersion = trim((string) ($business?->whatsapp_api_version ?: config('services.whatsapp.api_version', 'v20.0')));
        $version = preg_match('/^v\d+\.\d+$/', $rawVersion) ? $rawVersion : 'v20.0';
        if ($phoneNumberId !== '' && ! preg_match('/^\d+$/', $phoneNumberId)) {
            $phoneNumberId = '';
        }

        $to = $invoice->customer?->whatsappDigits() ?: $this->normalizeDigits($recipient);

        if ($token === '' || $phoneNumberId === '') {
            Log::info('CollectNG WhatsApp Cloud credentials missing; reminder logged only.', [
                'invoice_id' => $invoice->id,
                'business_id' => $invoice->business_id,
                'recipient' => $to,
            ]);

            return new NotificationResult(
                success: true,
                provider: 'whatsapp_log',
                status: ChaserLog::STATUS_LOGGED,
            );
        }

        if ($to === '') {
            return new NotificationResult(
                success: false,
                provider: 'whatsapp_cloud',
                status: ChaserLog::STATUS_FAILED,
                errorMessage: 'Customer WhatsApp phone number is missing.',
            );
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
        ];

        $templateName = trim((string) ($options['template_name'] ?? ''));
        if ($templateName !== '') {
            $languageCode = trim((string) ($options['template_language'] ?? 'en')) ?: 'en';
            $params = array_values((array) ($options['template_params'] ?? [$message]));

            $templatePayload = [
                'name' => $templateName,
                'language' => [
                    'code' => $languageCode,
                ],
            ];

            if ($params !== []) {
                $templatePayload['components'] = [
                    [
                        'type' => 'body',
                        'parameters' => array_map(
                            fn ($val) => ['type' => 'text', 'text' => (string) $val],
                            $params
                        ),
                    ],
                ];
            }

            $payload['type'] = 'template';
            $payload['template'] = $templatePayload;
        } else {
            $payload['type'] = 'text';
            $payload['text'] = [
                'preview_url' => true,
                'body' => $message,
            ];
        }

        $endpoint = "https://graph.facebook.com/{$version}/{$phoneNumberId}/messages";
        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(15)
            ->post($endpoint, $payload);

        if ($response->serverError()) {
            throw new RuntimeException('WhatsApp Cloud API server error: '.$response->status());
        }

        if ($response->failed()) {
            $rawErr = (string) ($response->json('error.message') ?? $response->body());
            $err = Str::limit(str_replace($token, '[REDACTED]', $rawErr), 500);

            return new NotificationResult(
                success: false,
                provider: 'whatsapp_cloud',
                status: ChaserLog::STATUS_FAILED,
                errorMessage: $err !== '' ? $err : 'WhatsApp Cloud API rejected the request.',
            );
        }

        return new NotificationResult(
            success: true,
            provider: 'whatsapp_cloud',
            status: ChaserLog::STATUS_SENT,
            providerMessageId: $response->json('messages.0.id'),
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
