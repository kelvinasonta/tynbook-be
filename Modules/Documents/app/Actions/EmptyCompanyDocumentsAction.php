<?php

namespace Modules\Documents\Actions;

use Modules\Auth\Models\User;
use Modules\Documents\Models\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class EmptyCompanyDocumentsAction
{
    public function __construct(
        private readonly DeleteCompanyDocumentAction $deleteAction,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Permanently delete all documents in the business's vault.
     */
    public function execute(
        Business $business,
        User $actor,
        ?string $ipAddress = null,
    ): int {
        $deletedCount = 0;

        CompanyDocument::query()
            ->orderBy('id')
            ->chunkById(100, function ($documents) use ($business, &$deletedCount): void {
                foreach ($documents as $document) {
                    $this->deleteAction->deleteRecordAndFile($business, $document);
                    $deletedCount++;
                }
            });

        if ($deletedCount > 0) {
            $this->audit->log($business, $actor, 'documents.vault_emptied', null, [
                'deleted_count' => $deletedCount,
            ], $ipAddress);
        }

        return $deletedCount;
    }
}
