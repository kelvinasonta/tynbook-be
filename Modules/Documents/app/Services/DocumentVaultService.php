<?php

namespace Modules\Documents\Services;

use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Documents\Actions\DeleteCompanyDocumentAction;
use Modules\Documents\Actions\ListCompanyDocumentsAction;
use Modules\Documents\Actions\UploadCompanyDocumentAction;
use Modules\Documents\Data\StoreDocumentVaultData;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentVaultService
{
    public function __construct(
        private readonly ListCompanyDocumentsAction $listAction,
        private readonly UploadCompanyDocumentAction $uploadAction,
        private readonly DeleteCompanyDocumentAction $deleteAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForBusiness(
        ?string $folder,
        ?string $entityType,
        ?int $entityId,
        string $search,
    ): array {
        return $this->listAction->execute($folder, $entityType, $entityId, $search);
    }

    public function upload(Business $business, User $actor, StoreDocumentVaultData $data, ?string $ipAddress = null): CompanyDocument
    {
        return $this->uploadAction->execute($business, $actor, $data, $ipAddress);
    }

    public function delete(Business $business, int $documentId, User $actor, ?string $ipAddress = null): void
    {
        $this->deleteAction->execute($business, $documentId, $actor, $ipAddress);
    }

    public function downloadResponse(Business $business, int $documentId): StreamedResponse
    {
        $document = $this->listAction->findById($documentId);
        $expectedPrefix = "tenants/{$business->id}/documents/";

        abort_if(
            empty($document->storage_path)
            || ! str_starts_with($document->storage_path, $expectedPrefix)
            || ! Storage::disk((string) config('filesystems.private_disk', 's3'))->exists($document->storage_path),
            404,
            'Document file not found in private vault storage.'
        );

        $downloadName = str_replace(['"', "\r", "\n", '\\', '/'], '_', $document->original_name ?: "document-{$document->id}");

        return Storage::disk((string) config('filesystems.private_disk', 's3'))->download(
            $document->storage_path,
            $downloadName,
            [
                'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }
}
