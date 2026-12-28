<?php

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Documents\Data\StoreDocumentVaultData;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class UploadCompanyDocumentAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    public function execute(
        Business $business,
        User $actor,
        StoreDocumentVaultData $data,
        ?string $ipAddress = null,
    ): CompanyDocument {
        $file = $data->file;
        $incomingBytes = (int) ($file->getSize() ?? 0);
        $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));

        $originalName = mb_substr(basename($file->getClientOriginalName()), 0, 255);
        $fallbackTitle = pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName;
        $title = $data->title !== null
            ? mb_substr($data->title, 0, 180)
            : mb_substr($fallbackTitle, 0, 180);

        $folder = $data->folder !== null
            ? strtolower(preg_replace('/\s+/', '-', $data->folder) ?: 'general')
            : 'general';

        $mimeType = mb_substr((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'), 0, 120);
        $storagePath = null;

        try {
            $document = DB::transaction(function () use (
                $business,
                $actor,
                $data,
                $file,
                $incomingBytes,
                $disk,
                $originalName,
                $title,
                $folder,
                $mimeType,
                &$storagePath
            ): CompanyDocument {
                Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

                $usedBytes = (int) CompanyDocument::query()->sum('size_bytes');
                if (! $this->entitlements->canUploadDocument($business, $usedBytes, $incomingBytes)) {
                    $plan = $this->entitlements->planFor($business);
                    $planName = (string) ($plan['name'] ?? 'Starter');
                    abort(402, "Document Vault storage quota reached on your {$planName} plan. Delete unused files or upgrade your plan.");
                }

                $storagePath = $disk->putFile("tenants/{$business->id}/documents", $file);
                abort_if($storagePath === false, 500, 'Unable to store uploaded document.');

                return CompanyDocument::create([
                    'title' => $title,
                    'folder' => mb_substr($folder, 0, 64),
                    'original_name' => $originalName,
                    'mime_type' => $mimeType,
                    'size_bytes' => $incomingBytes,
                    'storage_path' => $storagePath,
                    'entity_type' => $data->entity_type,
                    'entity_id' => $data->entity_id,
                    'uploaded_by' => $actor->id,
                ]);
            });
        } catch (\Throwable $e) {
            if (is_string($storagePath) && $storagePath !== '' && $disk->exists($storagePath)) {
                $disk->delete($storagePath);
            }
            throw $e;
        }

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
