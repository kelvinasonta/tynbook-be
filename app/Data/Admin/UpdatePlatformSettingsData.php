<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpdatePlatformSettingsRequest;

readonly class UpdatePlatformSettingsData
{
    /**
     * @param  array<string, mixed>|null  $settings
     */
    public function __construct(
        public ?string $key,
        public mixed $value,
        public ?array $settings,
        public ?string $activePaymentProvider,
    ) {}

    public static function fromRequest(UpdatePlatformSettingsRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            key: ! empty($validated['key']) ? (string) $validated['key'] : null,
            value: $validated['value'] ?? null,
            settings: ! empty($validated['settings']) && is_array($validated['settings']) ? $validated['settings'] : null,
            activePaymentProvider: ! empty($validated['active_payment_provider']) ? (string) $validated['active_payment_provider'] : null,
        );
    }
}
