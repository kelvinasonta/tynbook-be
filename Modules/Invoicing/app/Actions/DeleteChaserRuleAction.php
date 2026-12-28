<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Models\User;
use Modules\Notifications\Models\ChaserRule;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class DeleteChaserRuleAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, ChaserRule $rule, User $actor, ?string $ipAddress = null): void
    {
        $ruleName = $rule->name;
        $rule->delete();

        $this->audit->log($business, $actor, 'chaser.rule_deleted', null, [
            'rule_name' => $ruleName,
        ], $ipAddress);
    }
}
