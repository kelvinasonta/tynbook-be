<?php

namespace Modules\Invoicing\Actions;

use Modules\Notifications\Models\ChaserRule;

class UpdateChaserRuleAction
{
    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(ChaserRule $chaserRule, array $validated): ChaserRule
    {
        $chaserRule->update($validated);

        return $chaserRule->fresh();
    }
}
