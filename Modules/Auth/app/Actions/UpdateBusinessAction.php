<?php

namespace Modules\Auth\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\SecurityHelpers;

class UpdateBusinessAction
{
    private const TRACKED_FIELDS = [
        'name',
        'rc_number',
        'tin',
        'tax_office',
        'email',
        'phone',
        'address',
        'bank_name',
        'account_number',
        'account_name',
        'paystack_payment_link',
        'preferred_payment_gateway',
        'paystack_public_key',
        'flutterwave_public_key',
        'default_vat_rate',
        'vat_registered',
        'default_wht_rate',
        'wht_agent',
        'invoice_prefix',
        'currency',
        'credit_limit_mode',
    ];

    private const BANK_FIELDS = [
        'bank_name',
        'account_number',
        'account_name',
        'paystack_payment_link',
        'preferred_payment_gateway',
        'paystack_public_key',
        'flutterwave_public_key',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Business
    {
        if (! empty($validated['einvoice_endpoint_url'])) {
            SecurityHelpers::assertSafeOutboundUrl($validated['einvoice_endpoint_url']);
        }

        $secretPairs = [
            'paystack_secret_key' => 'clear_paystack_secret_key',
            'bachs_secret_key' => 'clear_bachs_secret_key',
            'bachs_webhook_secret' => 'clear_bachs_secret_key',
            'flutterwave_secret_key' => 'clear_flutterwave_secret_key',
            'flutterwave_encryption_key' => 'clear_flutterwave_secret_key',
            'flutterwave_webhook_secret' => 'clear_flutterwave_secret_key',
            'einvoice_api_secret' => null,
        ];

        foreach ($secretPairs as $field => $clearFlag) {
            if ($clearFlag !== null && ! empty($validated[$clearFlag])) {
                $validated[$field] = null;
            } elseif (array_key_exists($field, $validated)) {
                $trimmed = trim((string) $validated[$field]);
                if ($trimmed === '') {
                    unset($validated[$field]);
                } else {
                    $validated[$field] = $trimmed;
                }
            }
        }
        unset(
            $validated['clear_paystack_secret_key'],
            $validated['clear_bachs_secret_key'],
            $validated['clear_flutterwave_secret_key']
        );

        $before = $business->only(self::TRACKED_FIELDS);

        $business->update($validated);
        $fresh = $business->fresh();
        $changes = AuditLogger::diff($before, $fresh->only(self::TRACKED_FIELDS), self::TRACKED_FIELDS);

        if ($changes !== []) {
            $bankFieldsChanged = array_intersect(array_keys($changes), self::BANK_FIELDS) !== [];

            $this->audit->log(
                $fresh,
                $actor,
                $bankFieldsChanged ? 'organization.bank_details_updated' : 'organization.updated',
                $fresh,
                ['changes' => $changes],
                $ipAddress
            );
        }

        return $fresh;
    }
}
