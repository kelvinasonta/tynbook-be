<?php

namespace Modules\Documents\Actions;

use Modules\Auth\Models\User;
use Modules\Documents\Data\DocumentTemplateData;
use Modules\Documents\Services\DocumentTemplateService;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class UpdateDocumentTemplateAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        DocumentTemplate $template,
        User $actor,
        DocumentTemplateData $data,
        ?string $ipAddress = null,
    ): DocumentTemplate {
        $template->update($data->attributes);
        $fresh = $data->isDefault ? $this->templates->setDefault($template->fresh()) : $template->fresh();

        $this->audit->log($business, $actor, 'template.updated', $fresh, [
            'name' => $fresh->name,
            'style' => $fresh->style,
        ], $ipAddress);

        return $fresh;
    }
}
