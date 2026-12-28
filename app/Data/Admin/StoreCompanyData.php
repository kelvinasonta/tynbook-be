<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\StoreCompanyRequest;

readonly class StoreCompanyData
{
    /**
     * @param  list<string>|null  $enabledModules
     */
    public function __construct(
        public string $name,
        public ?string $industry,
        public ?string $email,
        public ?string $phone,
        public ?string $address,
        public ?string $rcNumber,
        public ?string $tin,
        public string $plan,
        public string $subscriptionStatus,
        public ?array $enabledModules,
        public ?int $ownerId,
        public ?string $ownerEmail,
        public ?string $ownerName,
        public ?string $ownerPassword,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(StoreCompanyRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            name: (string) $validated['name'],
            industry: $validated['industry'] ?? null,
            email: $validated['email'] ?? null,
            phone: $validated['phone'] ?? null,
            address: $validated['address'] ?? null,
            rcNumber: $validated['rc_number'] ?? null,
            tin: $validated['tin'] ?? null,
            plan: (string) ($validated['plan'] ?? 'starter'),
            subscriptionStatus: (string) ($validated['subscription_status'] ?? 'active'),
            enabledModules: array_key_exists('enabled_modules', $validated) && is_array($validated['enabled_modules'])
                ? array_values($validated['enabled_modules'])
                : null,
            ownerId: ! empty($validated['owner_id']) ? (int) $validated['owner_id'] : null,
            ownerEmail: isset($validated['owner_email']) ? (string) $validated['owner_email'] : null,
            ownerName: isset($validated['owner_name']) ? (string) $validated['owner_name'] : null,
            ownerPassword: isset($validated['owner_password']) ? (string) $validated['owner_password'] : null,
            ipAddress: $request->ip(),
        );
    }
}
