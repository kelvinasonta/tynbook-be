<?php

namespace Modules\Customers\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\MessagingDispatchService;

class UpdateCustomerCommunicationPreferencesAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{customer: Customer, communication_preferences: array<string, mixed>}
     */
    public function execute(
        Business $business,
        Customer $customer,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): array {
        $current = MessagingDispatchService::normalizeCustomerPreferences($customer->communication_preferences);
        $incomingChannels = is_array($validated['channels'] ?? null) ? $validated['channels'] : [];

        $merged = [
            'opt_out' => array_key_exists('opt_out', $validated)
                ? (bool) $validated['opt_out']
                : $current['opt_out'],
            'channels' => [
                'email' => array_key_exists('email', $incomingChannels)
                    ? (bool) $incomingChannels['email']
                    : $current['channels']['email'],
                'whatsapp' => array_key_exists('whatsapp', $incomingChannels)
                    ? (bool) $incomingChannels['whatsapp']
                    : $current['channels']['whatsapp'],
                'sms' => array_key_exists('sms', $incomingChannels)
                    ? (bool) $incomingChannels['sms']
                    : $current['channels']['sms'],
            ],
            'preferred_channel' => array_key_exists('preferred_channel', $validated)
                ? $validated['preferred_channel']
                : $current['preferred_channel'],
        ];

        $customer->update(['communication_preferences' => $merged]);

        $this->audit->log($business, $actor, 'customer.communication_preferences_updated', $customer, [
            'customer_id' => $customer->id,
            'communication_preferences' => $merged,
        ], $ipAddress);

        return [
            'customer' => $customer->fresh(),
            'communication_preferences' => $merged,
        ];
    }
}
