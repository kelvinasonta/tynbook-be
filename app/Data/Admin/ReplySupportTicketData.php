<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\ReplySupportTicketRequest;
use App\Http\Requests\Admin\UpdateTicketStatusRequest;

readonly class ReplySupportTicketData
{
    public function __construct(
        public string $message,
        public ?string $status,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(ReplySupportTicketRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            message: (string) $validated['message'],
            status: $validated['status'] ?? null,
            ipAddress: $request->ip(),
        );
    }
}
