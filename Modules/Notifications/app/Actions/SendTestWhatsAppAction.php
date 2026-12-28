<?php

namespace Modules\Notifications\Actions;

use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Notifications\Services\NotificationResult;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Workspace\Models\Business;

class SendTestWhatsAppAction
{
    public function __construct(
        private readonly MetaCloudApiClient $client,
        private readonly WhatsAppCredentialResolver $credentials,
    ) {}

    /**
     * @return array{
     *   success: bool,
     *   mode: string,
     *   phone_number_id: string,
     *   to_phone: ?string,
     *   result: NotificationResult
     * }
     */
    public function handle(Business $business, string $rawPhone, ?string $customMessage = null): array
    {
        $resolved = $this->credentials->resolveWhatsApp($business);
        $e164 = PhoneNormalizer::toE164($rawPhone);

        if ($e164 === '') {
            return [
                'success' => false,
                'mode' => $resolved['source'],
                'phone_number_id' => $resolved['phone_number_id'],
                'to_phone' => null,
                'result' => new NotificationResult(
                    success: false,
                    provider: 'whatsapp_cloud',
                    status: 'failed',
                    errorMessage: 'Enter a valid WhatsApp phone number with country code (e.g. +2348031234567).',
                ),
            ];
        }

        $body = trim((string) ($customMessage ?? ''));
        if ($body === '') {
            $brandName = PlatformBrand::name();
            $body = "Hello from {$business->name}! Your {$brandName} WhatsApp integration is connected and ready ({$resolved['source']}).";
        }

        $result = $this->client->sendText(
            business: $business,
            toPhone: $e164,
            body: $body,
            dispatchType: 'test',
            relatedType: Business::class,
            relatedId: $business->id,
        );

        return [
            'success' => $result->success,
            'mode' => $resolved['source'],
            'phone_number_id' => $resolved['phone_number_id'],
            'to_phone' => $e164,
            'result' => $result,
        ];
    }
}
