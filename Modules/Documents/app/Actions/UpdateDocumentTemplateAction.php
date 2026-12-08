<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;

class UpdateDocumentTemplateAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        DocumentTemplate $template,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): DocumentTemplate {
        $setDefault = (bool) ($validated['is_default'] ?? false);
        unset($validated['is_default']);

        $template->update($validated);
        $fresh = $setDefault ? $this->templates->setDefault($template->fresh()) : $template->fresh();

        $this->audit->log($business, $actor, 'template.updated', $fresh, [
            'name' => $fresh->name,
            'style' => $fresh->style,
        ], $ipAddress);

        return $fresh;
    }
}
