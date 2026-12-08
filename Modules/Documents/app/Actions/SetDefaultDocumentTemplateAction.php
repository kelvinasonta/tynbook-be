<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;

class SetDefaultDocumentTemplateAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        DocumentTemplate $template,
        User $actor,
        ?string $ipAddress = null,
    ): DocumentTemplate {
        $updated = $this->templates->setDefault($template);

        $this->audit->log($business, $actor, 'template.default_changed', $updated, [
            'type' => $updated->type,
            'name' => $updated->name,
        ], $ipAddress);

        return $updated;
    }
}
