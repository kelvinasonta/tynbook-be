<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Notifications\Models\WhatsAppOutboundDispatch;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;
use RuntimeException;

class MetaCloudApiClient
{
    public function __construct(
        private readonly WhatsAppCredentialResolver $credentials,
    ) {}

    /**
     * Send a free-form text message via Meta WhatsApp Cloud API.
     */
    public function sendText(
        ?Business $business,
        string $toPhone,
        string $body,
        string $dispatchType = 'chaser',
        ?string $relatedType = null,
        ?int $relatedId = null,
        ?int $chaserLogId = null,
        bool $previewUrl = true,
    ): NotificationResult {
        $resolved = $this->credentials->resolveWhatsApp($business);

        return $this->dispatchMessage(
            $business,
            $resolved,
            $toPhone,
            [
                'type' => 'text',
                'text' => [
                    'preview_url' => $previewUrl,
                    'body' => $body,
                ],
            ],
            $dispatchType,
            $relatedType,
            $relatedId,
            $chaserLogId
        );
    }

    /**
     * Send up to 3 Quick Reply interactive buttons (within 24h window).
     *
     * @param  list<array{id: string, title: string}>  $buttons
     */
    public function sendInteractiveButtons(
        ?Business $business,
        string $toPhone,
        string $body,
        array $buttons,
        ?string $headerText = null,
        ?string $footerText = null,
        string $dispatchType = 'copilot',
        ?string $relatedType = null,
        ?int $relatedId = null,
        ?int $chaserLogId = null,
    ): NotificationResult {
        $resolved = $this->credentials->resolveWhatsApp($business);
        $interactive = [
            'type' => 'button',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => [
                'buttons' => array_values(array_map(fn (array $btn) => [
                    'type' => 'reply',
                    'reply' => [
                        'id' => Str::limit($btn['id'], 256, ''),
                        'title' => Str::limit($btn['title'], 20, ''),
                    ],
                ], array_slice($buttons, 0, 3))),
            ],
        ];

        if ($headerText !== null && trim($headerText) !== '') {
            $interactive['header'] = ['type' => 'text', 'text' => Str::limit($headerText, 60, '')];
        }
        if ($footerText !== null && trim($footerText) !== '') {
            $interactive['footer'] = ['text' => Str::limit($footerText, 60, '')];
        }

        return $this->dispatchMessage(
            $business,
            $resolved,
            $toPhone,
            [
                'type' => 'interactive',
                'interactive' => $interactive,
            ],
            $dispatchType,
            $relatedType,
            $relatedId,
            $chaserLogId
        );
    }

    /**
     * Send an Interactive List message (up to 10 rows).
     *
     * @param  list<array{id: string, title: string, description?: string}>  $rows
     */
    public function sendInteractiveList(
        ?Business $business,
        string $toPhone,
        string $body,
        string $buttonLabel,
        string $sectionTitle,
        array $rows,
        string $dispatchType = 'copilot',
        ?string $relatedType = null,
        ?int $relatedId = null,
    ): NotificationResult {
        $resolved = $this->credentials->resolveWhatsApp($business);

        return $this->dispatchMessage(
            $business,
            $resolved,
            $toPhone,
            [
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'list',
                    'body' => ['text' => Str::limit($body, 1024, '')],
                    'action' => [
                        'button' => Str::limit($buttonLabel, 20, ''),
                        'sections' => [[
                            'title' => Str::limit($sectionTitle, 24, ''),
                            'rows' => array_values(array_map(fn (array $row) => array_filter([
                                'id' => Str::limit($row['id'], 200, ''),
                                'title' => Str::limit($row['title'], 24, ''),
                                'description' => isset($row['description']) ? Str::limit($row['description'], 72, '') : null,
                            ], fn ($v) => $v !== null), array_slice($rows, 0, 10))),
                        ]],
                    ],
                ],
            ],
            $dispatchType,
            $relatedType,
            $relatedId
        );
    }

    /**
     * Send an approved Meta template message.
     *
     * @param  list<string|int|float>  $bodyParams
     * @param  list<array<string, mixed>>  $extraComponents
     */
    public function sendTemplate(
        ?Business $business,
        string $toPhone,
        string $templateName,
        string $languageCode = 'en',
        array $bodyParams = [],
        array $extraComponents = [],
        string $dispatchType = 'chaser',
        ?string $relatedType = null,
        ?int $relatedId = null,
        ?int $chaserLogId = null,
    ): NotificationResult {
        $resolved = $this->credentials->resolveWhatsApp($business);

        $components = [];
        if ($bodyParams !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    fn ($val) => ['type' => 'text', 'text' => (string) $val],
                    array_values($bodyParams)
                ),
            ];
        }
        foreach ($extraComponents as $component) {
            $components[] = $component;
        }

        $templatePayload = [
            'name' => $templateName,
            'language' => ['code' => $languageCode ?: 'en'],
        ];
        if ($components !== []) {
            $templatePayload['components'] = $components;
        }

        return $this->dispatchMessage(
            $business,
            $resolved,
            $toPhone,
            [
                'type' => 'template',
                'template' => $templatePayload,
            ],
            $dispatchType,
            $relatedType,
            $relatedId,
            $chaserLogId
        );
    }

    /**
     * @param  array{source: string, token: string, phone_number_id: string, api_version: string}  $resolved
     * @param  array<string, mixed>  $messageContent
     */
    private function dispatchMessage(
        ?Business $business,
        array $resolved,
        string $toPhone,
        array $messageContent,
        string $dispatchType,
        ?string $relatedType,
        ?int $relatedId,
        ?int $chaserLogId = null,
    ): NotificationResult {
        $token = $resolved['token'];
        $phoneNumberId = $resolved['phone_number_id'];
        $version = $resolved['api_version'];
        $to = PhoneNormalizer::toWhatsAppDigits($toPhone);

        if ($token === '' || $phoneNumberId === '') {
            return new NotificationResult(
                success: false,
                provider: 'whatsapp_unconfigured',
                status: 'failed',
                errorMessage: 'WhatsApp Cloud API credentials are not configured.',
            );
        }

        if ($to === '') {
            return new NotificationResult(
                success: false,
                provider: 'whatsapp_cloud',
                status: 'failed',
                errorMessage: 'Recipient WhatsApp phone number is invalid or missing.',
            );
        }

        $payload = array_merge([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
        ], $messageContent);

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
                status: 'failed',
                errorMessage: $err !== '' ? $err : 'WhatsApp Cloud API rejected the message.',
            );
        }

        $wamid = $response->json('messages.0.id');
        if (is_string($wamid) && $wamid !== '') {
            WhatsAppOutboundDispatch::updateOrCreate(
                ['wamid' => $wamid],
                [
                    'business_id' => $business?->id,
                    'phone_number_id' => $phoneNumberId,
                    'recipient_phone' => '+'.$to,
                    'dispatch_type' => $dispatchType,
                    'related_type' => $relatedType,
                    'related_id' => $relatedId,
                    'chaser_log_id' => $chaserLogId,
                    'meta_status' => 'sent',
                    'sent_at' => now(),
                ]
            );
        }

        return new NotificationResult(
            success: true,
            provider: 'whatsapp_cloud',
            status: 'sent',
            providerMessageId: is_string($wamid) ? $wamid : null,
        );
    }

    /**
     * Fetch media metadata and stream-download binary content from Meta Graph API.
     *
     * @param  list<string>  $allowedMimeTypes
     * @return array{bytes: string, mime_type: string, file_size: int}
     */
    public function downloadMedia(
        ?Business $business,
        string $mediaId,
        array $allowedMimeTypes = [],
        int $maxBytes = 10_485_760,
    ): array {
        $resolved = $this->credentials->resolveWhatsApp($business);
        $token = $resolved['token'];
        $version = $resolved['api_version'];

        if ($token === '') {
            throw new RuntimeException('WhatsApp Cloud API token is not configured.');
        }

        $cleanMediaId = trim($mediaId);
        if ($cleanMediaId === '') {
            throw new RuntimeException('Missing WhatsApp media ID.');
        }

        $metaResp = Http::withToken($token)
            ->acceptJson()
            ->timeout(15)
            ->get("https://graph.facebook.com/{$version}/{$cleanMediaId}");

        if ($metaResp->failed()) {
            $err = Str::limit(str_replace($token, '[REDACTED]', (string) ($metaResp->json('error.message') ?? $metaResp->body())), 300);
            throw new RuntimeException("Unable to inspect WhatsApp media metadata: {$err}");
        }

        $downloadUrl = trim((string) ($metaResp->json('url') ?? ''));
        if ($downloadUrl === '') {
            throw new RuntimeException('Meta media metadata did not return a download URL.');
        }

        SecurityHelpers::assertSafeOutboundUrl($downloadUrl);

        $reportedSize = (int) ($metaResp->json('file_size') ?? 0);
        if ($reportedSize > $maxBytes) {
            throw new RuntimeException('Uploaded media exceeds the maximum allowed file size.');
        }

        $rawMime = strtolower(trim(explode(';', (string) ($metaResp->json('mime_type') ?? ''))[0]));
        if ($allowedMimeTypes !== [] && $rawMime !== '' && ! in_array($rawMime, $allowedMimeTypes, true)) {
            throw new RuntimeException("Unsupported media MIME type ({$rawMime}).");
        }

        $fileResp = Http::withToken($token)
            ->timeout(30)
            ->get($downloadUrl);

        if ($fileResp->failed()) {
            throw new RuntimeException('Failed to download WhatsApp media binary.');
        }

        $bytes = $fileResp->body();
        $actualSize = strlen($bytes);
        if ($actualSize === 0) {
            throw new RuntimeException('Downloaded WhatsApp media file is empty.');
        }
        if ($actualSize > $maxBytes) {
            throw new RuntimeException('Downloaded WhatsApp media exceeds the maximum allowed file size.');
        }

        $detectedMime = $rawMime;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $sniffed = strtolower(trim((string) finfo_buffer($finfo, $bytes)));
                finfo_close($finfo);
                if ($sniffed !== '' && $sniffed !== 'application/octet-stream') {
                    $detectedMime = $sniffed;
                }
            }
        }

        if ($allowedMimeTypes !== [] && $detectedMime !== '' && ! in_array($detectedMime, $allowedMimeTypes, true)) {
            throw new RuntimeException("Unsupported detected media type ({$detectedMime}).");
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $detectedMime !== '' ? $detectedMime : 'application/octet-stream',
            'file_size' => $actualSize,
        ];
    }
}
