<?php

namespace Modules\Documents\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Documents\Services\DocumentTemplateService;

class DocumentTemplateManagementService
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForBusiness(Business $business, ?string $type = null): array
    {
        $this->templates->ensureDefaultTemplates($business);

        $templates = $business->documentTemplates()
            ->when($type && in_array($type, DocumentTemplate::TYPES, true), fn ($q) => $q->where('type', $type))
            ->orderBy('type')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        return [
            'templates' => $templates,
            'types' => DocumentTemplateService::typeMetadata(),
            'styles' => DocumentTemplateService::styleMetadata(),
            'variables' => DocumentTemplateService::variableCatalog(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(
        Business $business,
        DocumentTemplate $template,
        ?Invoice $invoice,
        ?string $emailSubject,
        ?string $bodyTemplate,
    ): array {
        $frontendUrl = (string) config('app.frontend_url', 'http://localhost:5173');
        $vars = $this->templates->resolveVariables($business, $invoice, null, $frontendUrl);

        $subject = $emailSubject ?? $template->email_subject ?? '';
        $body = $bodyTemplate ?? $template->body_template ?? '';

        return [
            'rendered_subject' => $this->templates->renderPlainText((string) $subject, $vars),
            'rendered_body' => $this->templates->renderPlainText((string) $body, $vars),
            'rendered_html' => $this->templates->renderSafeHtml((string) $body, $vars),
            'variables_used' => $vars,
        ];
    }
}
