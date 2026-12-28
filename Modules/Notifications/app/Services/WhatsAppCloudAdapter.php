<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Facades\Log;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Models\ChaserLog;
use Modules\Shared\Support\PhoneNormalizer;

class WhatsAppCloudAdapter implements NotificationChannel
{
    public function __construct(
        private readonly ?WhatsAppCredentialResolver $credentials = null,
        private readonly ?MetaCloudApiClient $meta = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function send(Invoice $invoice, string $recipient, string $message, string $paymentLink, array $options = []): NotificationResult
    {
        $invoice->loadMissing(['customer', 'business']);
        $business = $invoice->business;

        $resolver = $this->credentials ?? app(WhatsAppCredentialResolver::class);
        $client = $this->meta ?? app(MetaCloudApiClient::class);
        $resolved = $resolver->resolveWhatsApp($business);

        $token = $resolved['token'];
        $phoneNumberId = $resolved['phone_number_id'];
        $to = $invoice->customer?->whatsappDigits() ?: PhoneNormalizer::toWhatsAppDigits($recipient);

        if ($token === '' || $phoneNumberId === '') {
            Log::info('TynBook WhatsApp Cloud credentials missing; reminder logged only.', [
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

        $chaserLogId = isset($options['chaser_log_id']) ? (int) $options['chaser_log_id'] : null;
        $templateName = trim((string) ($options['template_name'] ?? ''));

        if ($templateName !== '') {
            $languageCode = trim((string) ($options['template_language'] ?? 'en')) ?: 'en';
            $params = array_values((array) ($options['template_params'] ?? [$message]));
            $extraComponents = [];

            if ($templateName === 'tynbook_invoice_reminder_v1' || ! empty($options['interactive_template'])) {
                $extraComponents = [
                    [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => '0',
                        'parameters' => [
                            ['type' => 'text', 'text' => (string) $invoice->public_token],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'quick_reply',
                        'index' => '1',
                        'parameters' => [
                            ['type' => 'payload', 'payload' => "chaser:proof:{$invoice->uuid}"],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'quick_reply',
                        'index' => '2',
                        'parameters' => [
                            ['type' => 'payload', 'payload' => "chaser:defer:{$invoice->uuid}"],
                        ],
                    ],
                ];
            }

            return $client->sendTemplate(
                business: $business,
                toPhone: '+'.$to,
                templateName: $templateName,
                languageCode: $languageCode,
                bodyParams: $params,
                extraComponents: $extraComponents,
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
                chaserLogId: $chaserLogId,
            );
        }

        if (! empty($options['interactive_buttons'])) {
            return $client->sendInteractiveButtons(
                business: $business,
                toPhone: '+'.$to,
                body: $message,
                buttons: [
                    ['id' => "chaser:pay:{$invoice->uuid}", 'title' => 'Pay Now'],
                    ['id' => "chaser:proof:{$invoice->uuid}", 'title' => 'Upload Proof'],
                    ['id' => "chaser:defer:{$invoice->uuid}", 'title' => 'Need More Time'],
                ],
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
                chaserLogId: $chaserLogId,
            );
        }

        return $client->sendText(
            business: $business,
            toPhone: '+'.$to,
            body: $message,
            dispatchType: 'chaser',
            relatedType: 'invoice',
            relatedId: $invoice->id,
            chaserLogId: $chaserLogId,
        );
    }
}
