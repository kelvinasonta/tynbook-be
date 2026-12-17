<?php

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Documents\Data\StoreDocumentVaultData;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class UploadCompanyDocumentAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        User $actor,
        StoreDocumentVaultData $data,
        ?string $ipAddress = null,
    ): CompanyDocument {
        $file = $data->file;
        $storagePath = Storage::disk((string) config('filesystems.private_disk', 's3'))->putFile("tenants/{$business->id}/documents", $file);
        abort_if($storagePath === false, 500, 'Unable to store uploaded document.');

        $originalName = mb_substr(basename($file->getClientOriginalName()), 0, 255);
        $fallbackTitle = pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName;
        $title = $data->title !== null
            ? mb_substr($data->title, 0, 180)
            : mb_substr($fallbackTitle, 0, 180);

        $folder = $data->folder !== null
            ? strtolower(preg_replace('/\s+/', '-', $data->folder) ?: 'general')
            : 'general';

        $document = CompanyDocument::create([
            'title' => $title,
            'folder' => mb_substr($folder, 0, 64),
            'original_name' => $originalName,
            'mime_type' => mb_substr((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'), 0, 120),
            'size_bytes' => (int) ($file->getSize() ?? 0),
            'storage_path' => $storagePath,
            'entity_type' => $data->entity_type,
            'entity_id' => $data->entity_id,
            'uploaded_by' => $actor->id,
        ]);

        $this->audit->log($business, $actor, 'documents.uploaded', $document, [
            'title' => $document->title,
            'folder' => $document->folder,
            'original_name' => $document->original_name,
            'size_bytes' => $document->size_bytes,
        ], $ipAddress);

        $this->notifications->pulse($business, 'documents.uploaded', [
            'document_id' => $document->id,
            'title' => $document->title,
            'folder' => $document->folder,
        ]);

        return $document;
    }
}
