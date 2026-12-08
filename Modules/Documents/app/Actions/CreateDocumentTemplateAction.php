<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;

class CreateDocumentTemplateAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): DocumentTemplate
    {
        $template = $business->documentTemplates()->create([
            ...$validated,
            'is_default' => false,
        ]);

        if (! empty($validated['is_default'])) {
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
