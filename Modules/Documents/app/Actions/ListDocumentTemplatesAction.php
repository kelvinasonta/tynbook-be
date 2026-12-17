<?php

namespace Modules\Documents\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Documents\Services\DocumentTemplateService;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;

class ListDocumentTemplatesAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
    ) {}

    /**
     * @return Collection<int, DocumentTemplate>
     */
    public function execute(Business $business, ?string $type = null): Collection
    {
        $this->templates->ensureDefaultTemplates($business);

        return $business->documentTemplates()
            ->when($type && in_array($type, DocumentTemplate::TYPES, true), fn ($q) => $q->where('type', $type))
            ->orderBy('type')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    public function findInvoiceForPreview(Business $business, int $invoiceId): Invoice
    {
        return Invoice::where('business_id', $business->id)
            ->whereKey($invoiceId)
            ->firstOrFail();
    }
}
