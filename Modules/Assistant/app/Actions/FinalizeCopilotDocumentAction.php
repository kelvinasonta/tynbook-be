<?php

namespace Modules\Assistant\Actions;

use Modules\Auth\Models\User;
use Modules\Invoicing\Actions\CreateCopilotDocumentAction;
use Modules\Invoicing\Models\Invoice;
use Modules\Assistant\Models\CopilotSession;
use Modules\Workspace\Models\Business;

class FinalizeCopilotDocumentAction
{
    public function __construct(
        private readonly CreateCopilotDocumentAction $createDocument,
    ) {}

    /**
     * Delegate Copilot draft finalization to Modules\Invoicing without duplicating logic.
     *
     * @return array{
     *   success: bool,
     *   document: ?Invoice,
     *   approval_required: bool,
     *   credit_held: bool,
     *   email_sent: bool,
     *   message: string,
     *   public_url: ?string,
     *   app_url: ?string
     * }
     */
    public function execute(
        CopilotSession $session,
        Business $business,
        User $actor,
        bool $confirmSend,
        ?string $ipAddress = null,
    ): array {
        $context = is_array($session->context_json) ? $session->context_json : [];

        return $this->createDocument->execute(
            $session->uuid,
            $context,
            $business,
            $actor,
            $confirmSend,
            $ipAddress,
        );
    }
}
