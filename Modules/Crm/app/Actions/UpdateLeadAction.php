<?php

namespace Modules\Crm\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Crm\Services\CrmService;
use Modules\Notifications\Services\InAppNotificationService;

class UpdateLeadAction
{
    public function __construct(
        private readonly CrmService $crmService,
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, int $leadId, array $validated): Lead
    {
        $lead = Lead::findOrFail($leadId);

        if (
            $lead->converted_customer_id !== null
            && array_key_exists('stage', $validated)
            && $validated['stage'] !== 'converted'
        ) {
            throw ValidationException::withMessages([
                'stage' => ['Converted leads cannot be moved to another stage.'],
            ]);
        }

        if (array_key_exists('assigned_to', $validated) && $validated['assigned_to'] !== null) {
            $this->crmService->assertUserInBusiness($business, (int) $validated['assigned_to'], 'assigned_to');
        }

        $previousStage = $lead->stage;
        $lead->update($validated);
        $fresh = $lead->fresh();

        if ($previousStage !== $fresh->stage) {
            $this->notifications->pulse($business, 'lead.stage_updated', [
                'lead_id' => $fresh->id,
                'name' => $fresh->name,
                'from_stage' => $previousStage,
                'to_stage' => $fresh->stage,
            ]);
        }

        return $fresh;
    }
}
