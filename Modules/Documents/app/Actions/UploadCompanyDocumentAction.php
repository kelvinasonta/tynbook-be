<?php

namespace Modules\Documents\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class UploadCompanyDocumentAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): CompanyDocument {
        /** @var UploadedFile $file */
        $file = $validated['file'];
        $storagePath = Storage::disk((string) config('filesystems.private_disk', 's3'))->putFile("tenants/{$business->id}/documents", $file);
        abort_if($storagePath === false, 500, 'Unable to store uploaded document.');

        $originalName = mb_substr(basename($file->getClientOriginalName()), 0, 255);
        $fallbackTitle = pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName;
        $title = isset($validated['title']) && trim((string) $validated['title']) !== ''
            ? mb_substr(trim((string) $validated['title']), 0, 180)
            : mb_substr($fallbackTitle, 0, 180);

        $folder = isset($validated['folder']) && trim((string) $validated['folder']) !== ''
            ? strtolower(preg_replace('/\s+/', '-', trim((string) $validated['folder'])) ?: 'general')
            : 'general';

        $document = CompanyDocument::create([
            'title' => $title,
            'folder' => mb_substr($folder, 0, 64),
            'original_name' => $originalName,
            'mime_type' => mb_substr((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'), 0, 120),
            'size_bytes' => (int) ($file->getSize() ?? 0),
            'storage_path' => $storagePath,
            'entity_type' => $validated['entity_type'] ?? null,
            'entity_id' => $validated['entity_id'] ?? null,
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
