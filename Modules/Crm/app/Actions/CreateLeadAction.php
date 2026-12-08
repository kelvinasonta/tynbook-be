<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Auth\Models\User;
use Modules\Crm\Services\CrmService;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Services\Money;
use Modules\Workspace\Services\WorkflowEngineService;

class CreateLeadAction
{
    public function __construct(
        private readonly CrmService $crmService,
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated): Lead
    {
        if (! empty($validated['assigned_to'])) {
            $this->crmService->assertUserInBusiness($business, (int) $validated['assigned_to'], 'assigned_to');
        }

        $lead = Lead::create([
            'name' => $validated['name'],
            'company_name' => $validated['company_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'source' => $validated['source'] ?? 'direct',
            'stage' => $validated['stage'] ?? 'new',
            'estimated_value_kobo' => (int) ($validated['estimated_value_kobo'] ?? 0),
            'assigned_to' => $validated['assigned_to'] ?? $actor->id,
            'follow_up_at' => $validated['follow_up_at'] ?? null,
            'tags' => $validated['tags'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        $this->workflows->trigger($business, 'lead.created', [
            'entity_type' => 'lead',
            'entity_id' => $lead->id,
            'lead_id' => $lead->id,
            'name' => $lead->name,
            'company_name' => $lead->company_name ?? '',
            'stage' => $lead->stage,
            'source' => $lead->source,
            'amount_kobo' => $lead->estimated_value_kobo,
            'amount' => Money::formatNaira((int) $lead->estimated_value_kobo),
            'notify_user_id' => $lead->assigned_to ?? $business->owner_id,
        ], $actor);

        $this->notifications->pulse($business, 'lead.created', [
            'lead_id' => $lead->id,
            'name' => $lead->name,
            'stage' => $lead->stage,
            'estimated_value_kobo' => $lead->estimated_value_kobo,
        ]);

        return $lead;
    }
}
