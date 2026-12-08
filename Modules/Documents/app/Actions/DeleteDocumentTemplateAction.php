<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use InvalidArgumentException;

class DeleteDocumentTemplateAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        DocumentTemplate $template,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        if ($template->is_default) {
            throw new InvalidArgumentException('Cannot delete the active default template. Set another template as default first.');
        }

        $name = $template->name;
        $template->delete();

        $this->audit->log($business, $actor, 'template.deleted', null, [
            'name' => $name,
        ], $ipAddress);
    }
}
