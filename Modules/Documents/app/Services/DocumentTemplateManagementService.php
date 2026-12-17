<?php

namespace Modules\Documents\Services;

use Modules\Auth\Models\User;
use Modules\Documents\Actions\CreateDocumentTemplateAction;
use Modules\Documents\Actions\DeleteDocumentTemplateAction;
use Modules\Documents\Actions\DuplicateDocumentTemplateAction;
use Modules\Documents\Actions\ListDocumentTemplatesAction;
use Modules\Documents\Actions\SetDefaultDocumentTemplateAction;
use Modules\Documents\Actions\UpdateDocumentTemplateAction;
use Modules\Documents\Data\DocumentTemplateData;
use Modules\Documents\Data\PreviewDocumentTemplateData;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;

class DocumentTemplateManagementService
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly ListDocumentTemplatesAction $listAction,
        private readonly CreateDocumentTemplateAction $createAction,
        private readonly UpdateDocumentTemplateAction $updateAction,
        private readonly DuplicateDocumentTemplateAction $duplicateAction,
        private readonly SetDefaultDocumentTemplateAction $setDefaultAction,
        private readonly DeleteDocumentTemplateAction $deleteAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForBusiness(Business $business, ?string $type = null): array
    {
        return [
            'templates' => $this->listAction->execute($business, $type),
            'types' => DocumentTemplateService::typeMetadata(),
            'styles' => DocumentTemplateService::styleMetadata(),
            'variables' => DocumentTemplateService::variableCatalog(),
        ];
    }

    public function create(Business $business, User $actor, DocumentTemplateData $data, ?string $ipAddress = null): DocumentTemplate
    {
        return $this->createAction->execute($business, $actor, $data, $ipAddress);
    }

    public function update(
        Business $business,
        DocumentTemplate $template,
        User $actor,
        DocumentTemplateData $data,
        ?string $ipAddress = null,
    ): DocumentTemplate {
        return $this->updateAction->execute($business, $template, $actor, $data, $ipAddress);
    }

    public function duplicate(Business $business, DocumentTemplate $template, User $actor, ?string $ipAddress = null): DocumentTemplate
    {
        return $this->duplicateAction->execute($business, $template, $actor, $ipAddress);
    }

    public function setDefault(Business $business, DocumentTemplate $template, User $actor, ?string $ipAddress = null): DocumentTemplate
    {
        return $this->setDefaultAction->execute($business, $template, $actor, $ipAddress);
    }

    public function delete(Business $business, DocumentTemplate $template, User $actor, ?string $ipAddress = null): void
    {
        $this->deleteAction->execute($business, $template, $actor, $ipAddress);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(
        Business $business,
        DocumentTemplate $template,
        PreviewDocumentTemplateData $data,
    ): array {
        $invoice = $data->invoice_id !== null
            ? $this->listAction->findInvoiceForPreview($business, $data->invoice_id)
            : null;

        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl();
        $vars = $this->templates->resolveVariables($business, $invoice, null, $frontendUrl);

        $subject = $data->email_subject ?? $template->email_subject ?? '';
        $body = $data->body_template ?? $template->body_template ?? '';

        return [
            'rendered_subject' => $this->templates->renderPlainText((string) $subject, $vars),
            'rendered_body' => $this->templates->renderPlainText((string) $body, $vars),
            'rendered_html' => $this->templates->renderSafeHtml((string) $body, $vars),
            'variables_used' => $vars,
        ];
    }
}
