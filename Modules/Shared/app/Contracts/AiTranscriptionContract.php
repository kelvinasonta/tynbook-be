<?php

namespace Modules\Shared\Contracts;

interface AiTranscriptionContract
{
    public function transcribeAudio(
        string $audioBytes,
        string $mimeType,
        ?string $vocabularyHint = null,
    ): string;
}
