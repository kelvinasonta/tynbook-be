<?php

namespace Modules\Documents\Data;

final readonly class ReplySupportTicketData
{
    public function __construct(
        public string $message,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            message: trim((string) $data['message']),
        );
    }
}
