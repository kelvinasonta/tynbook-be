<?php

namespace Modules\Documents\Actions;

use Modules\Auth\Models\User;
use Modules\Documents\Models\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class BulkDeleteCompanyDocumentsAction
{
    public function __construct(
        private readonly DeleteCompanyDocumentAction $deleteAction,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Delete multiple selected documents belonging to the business.
     *
     * @param  array<int, int|string>  $documentIds
     */
    public function execute(
        Business $business,
        array $documentIds,
        User $actor,
        ?string $ipAddress = null,
    ): int {
        $ids = array_values(array_unique(array_map('intval', $documentIds)));
        if ($ids === []) {
            return 0;
        }

        $documents = CompanyDocument::query()->whereIn('id', $ids)->get();
        $deletedCount = 0;

        foreach ($documents as $document) {
            $this->deleteAction->deleteRecordAndFile($business, $document);
            $deletedCount++;
        }

        if ($deletedCount > 0) {
            $this->audit->log($business, $actor, 'documents.bulk_deleted', null, [
                'deleted_count' => $deletedCount,
                'document_ids' => $documents->pluck('id')->all(),
            ], $ipAddress);
        }

        return $deletedCount;
    }
}
