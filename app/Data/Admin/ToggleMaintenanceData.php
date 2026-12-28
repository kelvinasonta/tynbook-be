<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\ToggleMaintenanceRequest;

readonly class ToggleMaintenanceData
{
    public function __construct(
        public bool $hasEnabled,
        public ?bool $enabled,
        public ?string $message,
    ) {}

    public static function fromRequest(ToggleMaintenanceRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            hasEnabled: array_key_exists('enabled', $validated) && $validated['enabled'] !== null,
            enabled: array_key_exists('enabled', $validated) && $validated['enabled'] !== null ? (bool) $validated['enabled'] : null,
            message: $validated['message'] ?? null,
        );
    }
}
