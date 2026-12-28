<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Documents\Models\CompanyDocument;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;

class DeleteCompanyDocumentAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        int $documentId,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        $document = CompanyDocument::findOrFail($documentId);
        $meta = $this->deleteRecordAndFile($business, $document);

        $this->audit->log($business, $actor, 'documents.deleted', null, $meta, $ipAddress);
    }

    /**
     * Delete a single document's private storage object and database row.
     *
     * @return array{title: string, original_name: string, folder: string}
     */
    public function deleteRecordAndFile(Business $business, CompanyDocument $document): array
    {
        $expectedPrefix = "tenants/{$business->id}/documents/";

        abort_if(
            empty($document->storage_path) || ! str_starts_with($document->storage_path, $expectedPrefix),
            404,
            'Document file not found in private vault storage.'
        );

        $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));
        if ($disk->exists($document->storage_path)) {
            $disk->delete($document->storage_path);
        }

        $meta = [
            'title' => (string) $document->title,
            'original_name' => (string) $document->original_name,
            'folder' => (string) $document->folder,
        ];
        $document->delete();

        return $meta;
    }
}
