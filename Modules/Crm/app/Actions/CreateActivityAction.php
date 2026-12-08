<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Auth\Models\User;

class CreateActivityAction
{
    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated): CrmActivity
    {
        if ($validated['entity_type'] === 'customer') {
            $customer = Customer::findOrFail($validated['entity_id']);
            abort_if($customer->business_id !== $business->id, 404, 'Resource not found.');
        } elseif ($validated['entity_type'] === 'lead') {
            Lead::findOrFail($validated['entity_id']);
        } else {
            Deal::findOrFail($validated['entity_id']);
        }

        return CrmActivity::create([
            'entity_type' => $validated['entity_type'],
            'entity_id' => (int) $validated['entity_id'],
            'activity_type' => $validated['activity_type'],
            'subject' => $validated['subject'],
            'body' => $validated['body'] ?? null,
            'due_at' => $validated['due_at'] ?? null,
            'completed_at' => $validated['completed_at'] ?? null,
            'user_id' => $actor->id,
        ]);
    }
}
