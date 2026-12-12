<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Auth\Models\User;
use Modules\Crm\Services\CrmService;

class UpdateDealAction
{
    public function __construct(
        private readonly CrmService $crmService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, int $dealId, array $validated): Deal
    {
        $deal = Deal::findOrFail($dealId);

        if (array_key_exists('customer_id', $validated) && $validated['customer_id'] !== null) {
            $customer = Customer::findOrFail($validated['customer_id']);
            abort_if($customer->business_id !== $business->id, 404, 'Resource not found.');
        }

        if (array_key_exists('lead_id', $validated) && $validated['lead_id'] !== null) {
            Lead::findOrFail($validated['lead_id']);
        }

        if (array_key_exists('owner_id', $validated) && $validated['owner_id'] !== null) {
            $this->crmService->assertUserInBusiness($business, (int) $validated['owner_id'], 'owner_id');
        }

        $previousStage = $deal->stage;
        $newStage = (string) ($validated['stage'] ?? $previousStage);
        $transitionedToWon = $previousStage !== 'closed_won' && $newStage === 'closed_won';

        if (array_key_exists('stage', $validated)) {
            if ($newStage === 'closed_won') {
                $validated['closed_at'] = $deal->closed_at ?? now();
                $validated['probability'] = $validated['probability'] ?? 100;
            } elseif ($newStage === 'closed_lost') {
                $validated['closed_at'] = $deal->closed_at ?? now();
                $validated['probability'] = $validated['probability'] ?? 0;
            } else {
                $validated['closed_at'] = null;
            }
        }

        $deal->update($validated);
        $fresh = $deal->fresh();

        if ($transitionedToWon) {
            $this->crmService->dispatchDealWonEvents($business, $fresh, $actor);
        }

        return $fresh;
    }
}
