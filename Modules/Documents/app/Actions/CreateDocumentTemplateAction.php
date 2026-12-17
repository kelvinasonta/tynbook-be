<?php

namespace Modules\Documents\Actions;

use Modules\Auth\Models\User;
use Modules\Documents\Data\DocumentTemplateData;
use Modules\Documents\Services\DocumentTemplateService;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class CreateDocumentTemplateAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, DocumentTemplateData $data, ?string $ipAddress = null): DocumentTemplate
    {
        $template = $business->documentTemplates()->create([
            ...$data->attributes,
            'is_default' => false,
        ]);

        if ($data->isDefault) {
            $template = $this->templates->setDefault($template);
        }

        $this->audit->log($business, $actor, 'template.created', $template, [
            'name' => $template->name,
            'type' => $template->type,
            'style' => $template->style,
        ], $ipAddress);

        return $template;
    }
}
