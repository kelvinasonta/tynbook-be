<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpdateTicketStatusRequest;

readonly class UpdateTicketStatusData
{
    public function __construct(
        public string $status,
        public ?string $priority,
        public bool $hasAssignedTo,
        public mixed $assignedTo,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(UpdateTicketStatusRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            status: (string) $validated['status'],
            priority: $validated['priority'] ?? null,
            hasAssignedTo: array_key_exists('assigned_to', $validated),
            assignedTo: $validated['assigned_to'] ?? null,
            ipAddress: $request->ip(),
        );
    }
}
