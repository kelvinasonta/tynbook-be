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

        if (array_key_exists('einvoice_api_secret', $validated) && trim((string) $validated['einvoice_api_secret']) === '') {
            unset($validated['einvoice_api_secret']);
        }

        if (! empty($validated['clear_paystack_secret_key'])) {
            $validated['paystack_secret_key'] = null;
        } elseif (array_key_exists('paystack_secret_key', $validated)) {
            $trimmedSecret = trim((string) $validated['paystack_secret_key']);
            if ($trimmedSecret === '') {
                unset($validated['paystack_secret_key']);
            } else {
                $validated['paystack_secret_key'] = $trimmedSecret;
            }
        }
        unset($validated['clear_paystack_secret_key']);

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
