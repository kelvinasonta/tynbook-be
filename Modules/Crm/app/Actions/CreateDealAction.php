<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Auth\Models\User;
use Modules\Crm\Services\CrmService;

class CreateDealAction
{
    public function __construct(
        private readonly CrmService $crmService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated): Deal
    {
        if (! empty($validated['customer_id'])) {
            $customer = Customer::findOrFail($validated['customer_id']);
            abort_if($customer->business_id !== $business->id, 404, 'Resource not found.');
        }

        if (! empty($validated['lead_id'])) {
            Lead::findOrFail($validated['lead_id']);
        }

        if (! empty($validated['owner_id'])) {
            $this->crmService->assertUserInBusiness($business, (int) $validated['owner_id'], 'owner_id');
        }

        $stage = (string) ($validated['stage'] ?? 'qualification');
        $isClosed = in_array($stage, ['closed_won', 'closed_lost'], true);

        $deal = Deal::create([
            'title' => $validated['title'],
            'customer_id' => $validated['customer_id'] ?? null,
            'lead_id' => $validated['lead_id'] ?? null,
            'stage' => $stage,
            'value_kobo' => (int) ($validated['value_kobo'] ?? 0),
            'probability' => (int) ($validated['probability'] ?? ($stage === 'closed_won' ? 100 : ($stage === 'closed_lost' ? 0 : 50))),
            'expected_close_date' => $validated['expected_close_date'] ?? null,
            'owner_id' => $validated['owner_id'] ?? $actor->id,
            'closed_at' => $isClosed ? now() : null,
            'notes' => $validated['notes'] ?? null,
        ]);

        if ($stage === 'closed_won') {
            $this->crmService->dispatchDealWonEvents($business, $deal, $actor);
        }

        return $deal;
    }
}
