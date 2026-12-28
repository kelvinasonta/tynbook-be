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

        $paystackKeyChanged = false;
        if (! empty($validated['clear_paystack_secret_key'])) {
            $validated['paystack_secret_key'] = null;
            $paystackKeyChanged = ! empty($organization->paystack_secret_key);
        } elseif (array_key_exists('paystack_secret_key', $validated)) {
            $trimmedSecret = trim((string) $validated['paystack_secret_key']);
            if ($trimmedSecret === '') {
                unset($validated['paystack_secret_key']);
            } else {
                $validated['paystack_secret_key'] = $trimmedSecret;
                $paystackKeyChanged = true;
            }
        }
        unset($validated['clear_paystack_secret_key']);

        $bachsKeyChanged = false;
        if (! empty($validated['clear_bachs_secret_key'])) {
            $validated['bachs_secret_key'] = null;
            $validated['bachs_webhook_secret'] = null;
            $bachsKeyChanged = ! empty($organization->bachs_secret_key);
        } else {
            if (array_key_exists('bachs_secret_key', $validated)) {
                $trimmedBachs = trim((string) $validated['bachs_secret_key']);
                if ($trimmedBachs === '') {
                    unset($validated['bachs_secret_key']);
                } else {
                    $validated['bachs_secret_key'] = $trimmedBachs;
                    $bachsKeyChanged = true;
                }
            }
            if (array_key_exists('bachs_webhook_secret', $validated)) {
                $trimmedWebhook = trim((string) $validated['bachs_webhook_secret']);
                if ($trimmedWebhook === '') {
                    unset($validated['bachs_webhook_secret']);
                } else {
                    $validated['bachs_webhook_secret'] = $trimmedWebhook;
                    $bachsKeyChanged = true;
                }
            }
        }
        unset($validated['clear_bachs_secret_key']);

        $flutterwaveKeyChanged = false;
        if (! empty($validated['clear_flutterwave_secret_key'])) {
            $validated['flutterwave_secret_key'] = null;
            $validated['flutterwave_encryption_key'] = null;
            $validated['flutterwave_webhook_secret'] = null;
            $flutterwaveKeyChanged = ! empty($organization->flutterwave_secret_key);
        } else {
            foreach (['flutterwave_secret_key', 'flutterwave_encryption_key', 'flutterwave_webhook_secret'] as $flwSecret) {
                if (array_key_exists($flwSecret, $validated)) {
                    $trimmedFlw = trim((string) $validated[$flwSecret]);
                    if ($trimmedFlw === '') {
                        unset($validated[$flwSecret]);
                    } else {
                        $validated[$flwSecret] = $trimmedFlw;
                        $flutterwaveKeyChanged = true;
                    }
                }
            }
        }
        unset($validated['clear_flutterwave_secret_key']);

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
        $before = $organization->only($trackedFields);

        $organization->update($validated);
        $fresh = $organization->fresh();
        $changes = AuditLogger::diff($before, $fresh->only($trackedFields), $trackedFields);
        $bankFieldsChanged = $paystackKeyChanged || $bachsKeyChanged || $flutterwaveKeyChanged || array_intersect(
            array_keys($changes),
            ['bank_name', 'account_number', 'account_name', 'paystack_payment_link', 'preferred_payment_gateway', 'paystack_public_key', 'flutterwave_public_key']
        ) !== [];

        $this->audit->log(
            $fresh,
            $actor,
            $bankFieldsChanged ? 'organization.bank_details_updated' : 'organization.updated',
            $fresh,
            [
                'name' => $fresh->name,
                'changes' => $changes,
                ...($paystackKeyChanged ? ['paystack_secret_key_updated' => true] : []),
                ...($bachsKeyChanged ? ['bachs_credentials_updated' => true] : []),
                ...($flutterwaveKeyChanged ? ['flutterwave_credentials_updated' => true] : []),
            ],
            $ip
        );

        return $fresh;
    }
}
