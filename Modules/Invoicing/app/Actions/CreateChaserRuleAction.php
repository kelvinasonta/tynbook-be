<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserRule;

class CreateChaserRuleAction
{
    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, array $validated): ChaserRule
    {
        $eventType = $validated['event_type']
            ?? ($validated['trigger_days_offset'] > 0 ? 'overdue_notice' : 'payment_reminder');

        return $business->chaserRules()->create([
            ...$validated,
            'event_type' => $eventType,
            'whatsapp_template_language' => $validated['whatsapp_template_language'] ?? 'en',
            'is_active' => $validated['is_active'] ?? true,
        ]);
    }
}
