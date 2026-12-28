<?php

namespace Modules\Assistant\Data;

use Modules\Assistant\Http\Requests\SendCopilotMessageRequest;

readonly class CopilotWebMessageData
{
    public function __construct(
        public ?string $text,
        public ?string $actionId,
        public ?string $actionLabel,
        public ?string $currentPage,
        public ?string $ipAddress,
        public bool $hasAudio,
        public string $audioBytes,
        public string $audioMime,
        public bool $hasDocument,
        public string $documentBytes,
        public string $documentMime,
    ) {}

    public static function fromRequest(SendCopilotMessageRequest $request): self
    {
        $validated = $request->validated();

        $audioFile = $request->hasFile('audio') ? $request->file('audio') : null;
        $docFile = $request->hasFile('document') ? $request->file('document') : null;

        return new self(
            text: isset($validated['text']) ? trim((string) $validated['text']) : null,
            actionId: isset($validated['action_id']) ? trim((string) $validated['action_id']) : null,
            actionLabel: isset($validated['action_label']) ? trim((string) $validated['action_label']) : null,
            currentPage: is_string($validated['current_page'] ?? null) ? trim($validated['current_page']) : null,
            ipAddress: $request->ip(),
            hasAudio: $audioFile !== null,
            audioBytes: $audioFile ? (string) file_get_contents($audioFile->getRealPath()) : '',
            audioMime: $audioFile ? strtolower((string) ($audioFile->getMimeType() ?: $audioFile->getClientMimeType() ?: 'audio/webm')) : 'audio/webm',
            hasDocument: $docFile !== null,
            documentBytes: $docFile ? (string) file_get_contents($docFile->getRealPath()) : '',
            documentMime: $docFile ? (string) ($docFile->getMimeType() ?: 'image/jpeg') : 'image/jpeg',
        );
    }
}
