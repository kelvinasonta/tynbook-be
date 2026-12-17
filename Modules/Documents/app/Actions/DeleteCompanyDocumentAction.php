<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\CompanyDocument;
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
            'title' => $document->title,
            'original_name' => $document->original_name,
            'folder' => $document->folder,
        ];
        $document->delete();

        $this->audit->log($business, $actor, 'documents.deleted', null, $meta, $ipAddress);
    }
}
