<?php

namespace Modules\Notifications\Services;

use Modules\Shared\Contracts\AiTranscriptionContract;
use Modules\Workspace\Models\Business;
use RuntimeException;

class AudioTranscriptionService
{
    public const ALLOWED_AUDIO_MIMES = [
        'audio/ogg',
        'application/ogg',
        'audio/opus',
        'audio/mpeg',
        'audio/mp3',
        'audio/mp4',
        'audio/m4a',
        'audio/amr',
        'audio/aac',
        'audio/wav',
        'audio/x-wav',
        'audio/webm',
    ];

    private const NIGERIAN_SME_VOCAB_HINT = 'Nigerian B2B invoicing context: Naira (NGN), kobo, 7.5% VAT, 5% WHT, 10% WHT, proforma, quotation, LPO, "500k", "1.2m", "20 bags of cement".';

    public function __construct(
        private readonly MetaCloudApiClient $metaClient,
        private readonly ?AiTranscriptionContract $aiGateway = null,
    ) {}

    public function transcribeWhatsAppVoiceNote(
        ?Business $business,
        string $mediaId,
        int $maxBytes = 10_485_760,
    ): string {
        $downloaded = $this->metaClient->downloadMedia(
            business: $business,
            mediaId: $mediaId,
            allowedMimeTypes: self::ALLOWED_AUDIO_MIMES,
            maxBytes: $maxBytes,
        );

        return $this->transcribeBytes($downloaded['bytes'], $downloaded['mime_type']);
    }

    public function transcribeBytes(string $audioBytes, string $mimeType): string
    {
        $gateway = $this->aiGateway
            ?? (app()->bound(AiTranscriptionContract::class) ? app(AiTranscriptionContract::class) : null);
        if (! $gateway) {
            throw new RuntimeException('AI transcription service is unavailable.');
        }

        return $gateway->transcribeAudio(
            audioBytes: $audioBytes,
            mimeType: $mimeType,
            vocabularyHint: self::NIGERIAN_SME_VOCAB_HINT,
        );
    }
}
