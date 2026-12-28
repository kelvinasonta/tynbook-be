<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Support\Facades\DB;

class ConvertLeadToCustomerAction
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly AuditLogger $audit,
        private readonly InAppNotificationService $notifications,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{duplicate: bool, lead: Lead, customer: Customer|null}
     */
    public function execute(Business $business, User $actor, int $leadId, array $validated, ?string $ipAddress = null): array
    {
        $result = DB::connection('tenant')->transaction(function () use ($business, $leadId, $validated, $actor): array {
            $lead = Lead::whereKey($leadId)->lockForUpdate()->firstOrFail();

            if ($lead->converted_customer_id !== null) {
                return [
                    'duplicate' => true,
                    'lead' => $lead,
                    'customer' => null,
                ];
            }

            $customer = DB::transaction(function () use ($business, $lead, $validated): Customer {
                Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                if (! $this->entitlements->canCreateCustomer($business)) {
                    abort(402, 'Customer limit reached on your current plan. Upgrade to add more customers.');
                }

                return Customer::create([
                    'business_id' => $business->id,
                    'name' => $validated['name'] ?? $lead->name,
                    'company_name' => $validated['company_name'] ?? $lead->company_name,
                    'email' => $validated['email'] ?? $lead->email,
                    'phone' => mb_substr((string) ($validated['phone'] ?? $lead->phone ?? ''), 0, 32),
                    'tin' => $validated['tin'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'credit_limit_kobo' => 0,
                    'payment_terms_days' => (int) ($validated['payment_terms_days'] ?? 14),
                    'notes' => $validated['notes'] ?? $lead->notes,
                ]);
            });

            $lead->update([
                'converted_customer_id' => $customer->id,
                'converted_at' => now(),
                'stage' => 'converted',
            ]);

            Deal::where('lead_id', $lead->id)
                ->whereNull('customer_id')
                ->update(['customer_id' => $customer->id]);

            CrmActivity::create([
                'entity_type' => 'lead',
                'entity_id' => $lead->id,
                'activity_type' => 'converted',
                'subject' => "Lead converted to customer: {$customer->name}",
                'body' => "Created customer #{$customer->id} ({$customer->name}).",
                'completed_at' => now(),
                'user_id' => $actor->id,
            ]);

            return [
                'duplicate' => false,
                'lead' => $lead->fresh(),
                'customer' => $customer,
            ];
        });

        if ($result['duplicate']) {
            return $result;
        }

        /** @var Lead $lead */
        $lead = $result['lead'];
        /** @var Customer $customer */
        $customer = $result['customer'];

        $this->audit->log($business, $actor, 'crm.lead_converted', $customer, [
            'lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
        ], $ipAddress);

        $this->workflows->trigger($business, 'customer.created', [
            'entity_type' => 'customer',
            'entity_id' => $customer->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'lead_id' => $lead->id,
            'recipient_email' => $customer->email,
            'notify_user_id' => $lead->assigned_to ?? $business->owner_id,
        ], $actor);

        $this->notifications->pulse($business, 'lead.converted', [
            'lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
        ]);

        return $result;
    }
}
