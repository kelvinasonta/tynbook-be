<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Finance\Models\VirtualAccount;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Finance\Services\FinanceOsService;
use Illuminate\Support\Str;

class CreateVirtualAccountAction
{
    public function __construct(
        private readonly FinanceOsService $financeOs,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): VirtualAccount
    {
        $customer = null;
        if (! empty($validated['customer_id'])) {
            $customer = Customer::where('business_id', $business->id)
                ->whereKey((int) $validated['customer_id'])
                ->first();
            abort_if(! $customer, 404, 'Customer not found in this organization.');
        }

        $providedNumber = isset($validated['account_number']) ? trim((string) $validated['account_number']) : '';
        if ($providedNumber !== '') {
            abort_if(
                VirtualAccount::where('account_number', $providedNumber)->exists(),
                422,
                'This virtual account number is already assigned.'
            );
            $accountNumber = $providedNumber;
            $provider = $validated['provider'] ?? 'paystack_titan';
        } else {
            $accountNumber = $this->financeOs->generateUniqueNuban();
            $provider = $validated['provider'] ?? 'tynbook_sandbox_va';
        }

        $accountName = trim((string) ($validated['account_name'] ?? ''));
        if ($accountName === '') {
            $accountName = $customer
                ? ($customer->company_name ?: $customer->name)
                : "{$business->name} Collection VA";
        }

        $bankName = trim((string) ($validated['bank_name'] ?? ''));
        if ($bankName === '') {
            $bankName = $provider === 'paystack_titan'
                ? 'Paystack-Titan'
                : PlatformBrand::name().' Titan Sandbox';
        }

        $account = VirtualAccount::create([
            'customer_id' => $customer?->id,
            'account_name' => mb_substr($accountName, 0, 160),
            'account_number' => $accountNumber,
            'bank_name' => $bankName,
            'provider' => $provider,
            'provider_reference' => $validated['provider_reference'] ?? 'VA-'.strtoupper(Str::random(12)),
            'currency' => strtoupper((string) ($validated['currency'] ?? 'NGN')),
            'status' => 'active',
            'assigned_at' => $customer ? now() : null,
        ]);

        $this->audit->log($business, $actor, 'virtual_account.created', $account, [
            'account_number' => $account->account_number,
            'provider' => $account->provider,
            'customer_id' => $account->customer_id,
        ], $ipAddress);

        return $account;
    }
}
