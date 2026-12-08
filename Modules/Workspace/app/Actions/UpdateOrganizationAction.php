<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\SecurityHelpers;

class UpdateOrganizationAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $organization, User $actor, array $validated, ?string $ip): Business
    {
        if (! empty($validated['einvoice_endpoint_url'])) {
            SecurityHelpers::assertSafeOutboundUrl($validated['einvoice_endpoint_url']);
        }

        if (array_key_exists('slug', $validated) && empty($validated['slug'])) {
            unset($validated['slug']);
        }
        if (array_key_exists('einvoice_api_secret', $validated) && ($validated['einvoice_api_secret'] === null || trim((string) $validated['einvoice_api_secret']) === '')) {
            unset($validated['einvoice_api_secret']);
        }

        $trackedFields = [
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
        $before = $organization->only($trackedFields);

        $organization->update($validated);
        $fresh = $organization->fresh();
        $changes = AuditLogger::diff($before, $fresh->only($trackedFields), $trackedFields);
        $bankFieldsChanged = array_intersect(
            array_keys($changes),
            ['bank_name', 'account_number', 'account_name', 'paystack_payment_link']
        ) !== [];

        $this->audit->log(
            $fresh,
            $actor,
            $bankFieldsChanged ? 'organization.bank_details_updated' : 'organization.updated',
            $fresh,
            [
                'name' => $fresh->name,
                'changes' => $changes,
            ],
            $ip
        );

        return $fresh;
    }
}
