<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;

class DuplicateDocumentTemplateAction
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
        $copy = $this->templates->duplicate($template);

        $this->audit->log($business, $actor, 'template.duplicated', $copy, [
            'source_id' => $template->id,
            'name' => $copy->name,
        ], $ipAddress);

        return $copy;
    }
}
