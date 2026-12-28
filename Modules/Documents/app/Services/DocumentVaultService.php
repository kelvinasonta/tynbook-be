<?php

namespace Modules\Documents\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Documents\Actions\BulkDeleteCompanyDocumentsAction;
use Modules\Documents\Actions\DeleteCompanyDocumentAction;
use Modules\Documents\Actions\EmptyCompanyDocumentsAction;
use Modules\Documents\Actions\ExportAllCompanyDocumentsAction;
use Modules\Documents\Actions\ListCompanyDocumentsAction;
use Modules\Documents\Actions\UploadCompanyDocumentAction;
use Modules\Documents\Data\StoreDocumentVaultData;
use Modules\Invoicing\Models\Invoice;
use Modules\Documents\Models\CompanyDocument;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentVaultService
{
    public function __construct(
        private readonly ListCompanyDocumentsAction $listAction,
        private readonly UploadCompanyDocumentAction $uploadAction,
        private readonly DeleteCompanyDocumentAction $deleteAction,
        private readonly BulkDeleteCompanyDocumentsAction $bulkDeleteAction,
        private readonly EmptyCompanyDocumentsAction $emptyAction,
        private readonly ExportAllCompanyDocumentsAction $exportAllAction,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForBusiness(
        Business $business,
        ?string $folder,
        ?string $entityType,
        ?int $entityId,
        string $search,
    ): array {
        $result = $this->listAction->execute($folder, $entityType, $entityId, $search);
        $plan = $this->entitlements->planFor($business);
        $usedBytes = (int) CompanyDocument::query()->sum('size_bytes');
        $limitBytes = $this->entitlements->vaultStorageLimitBytesFor($business);

        return [
            ...$result,
            'storage' => [
                'used_bytes' => $usedBytes,
                'limit_bytes' => $limitBytes,
                'plan_id' => (string) ($plan['id'] ?? 'starter'),
                'plan_name' => (string) ($plan['name'] ?? 'Starter'),
            ],
        ];
    }

    public function upload(Business $business, User $actor, StoreDocumentVaultData $data, ?string $ipAddress = null): CompanyDocument
    {
        return $this->uploadAction->execute($business, $actor, $data, $ipAddress);
    }

    public function delete(Business $business, int $documentId, User $actor, ?string $ipAddress = null): void
    {
        $this->deleteAction->execute($business, $documentId, $actor, $ipAddress);
    }

    /**
     * @param  array<int, int|string>  $documentIds
     */
    public function bulkDelete(Business $business, array $documentIds, User $actor, ?string $ipAddress = null): int
    {
        return $this->bulkDeleteAction->execute($business, $documentIds, $actor, $ipAddress);
    }

    public function emptyVault(Business $business, User $actor, ?string $ipAddress = null): int
    {
        return $this->emptyAction->execute($business, $actor, $ipAddress);
    }

    public function resolveEntityId(Business $business, ?string $entityType, int|string|null $rawEntityId, bool $strict = false): ?int
    {
        if ($rawEntityId === null || trim((string) $rawEntityId) === '') {
            return null;
        }

        $raw = trim((string) $rawEntityId);
        if (ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        if (in_array($entityType, ['invoice', 'quote'], true) && Str::isUuid($raw)) {
            $id = Invoice::query()
                ->where('business_id', $business->id)
                ->where('uuid', $raw)
                ->value('id');

            if ($id !== null) {
                return (int) $id;
            }
        }

        if ($strict) {
            abort(404, 'Target entity not found for attachment.');
        }

        return -1;
    }

    /**
     * Link existing Document Vault files to a specific entity (e.g. invoice or quote).
     *
     * @param  array<int, int|string>  $documentIds
     * @return \Illuminate\Database\Eloquent\Collection<int, CompanyDocument>
     */
    public function attachToEntity(
        Business $business,
        array $documentIds,
        string $entityType,
        int|string $entityId,
    ) {
        $resolvedEntityId = $this->resolveEntityId($business, $entityType, $entityId, true);
        $ids = array_values(array_unique(array_map('intval', $documentIds)));
        $expectedPrefix = "tenants/{$business->id}/documents/";

        $documents = CompanyDocument::query()->whereIn('id', $ids)->get();
        foreach ($documents as $doc) {
            abort_if(
                empty($doc->storage_path) || ! str_starts_with($doc->storage_path, $expectedPrefix),
                404,
                'Document file not found in private vault storage.'
            );
            $doc->update([
                'entity_type' => $entityType,
                'entity_id' => $resolvedEntityId,
            ]);
        }

        return $documents->fresh();
    }

    public function exportAllResponse(Business $business, User $actor, ?string $ipAddress = null): BinaryFileResponse
    {
        $archive = $this->exportAllAction->execute($business, $actor, $ipAddress);

        return response()->download(
            $archive['path'],
            $archive['filename'],
            [
                'Content-Type' => 'application/zip',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]
        )->deleteFileAfterSend(true);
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
                'Content-Security-Policy' => "default-src 'none'",
                'Cache-Control' => 'private, no-store',
            ]
        );
    }
}
