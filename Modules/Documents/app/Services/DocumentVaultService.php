<?php

namespace Modules\Documents\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Auth\Models\User;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentVaultService
{
    /**
     * @return array<string, mixed>
     */
    public function listForBusiness(
        ?string $folder,
        ?string $entityType,
        ?int $entityId,
        string $search,
    ): array {
        $search = trim($search);

        $documents = CompanyDocument::query()
            ->when($folder !== null && $folder !== '', fn ($q) => $q->where('folder', $folder))
            ->when($entityType !== null && $entityType !== '', fn ($q) => $q->where('entity_type', $entityType))
            ->when($entityId !== null, fn ($q) => $q->where('entity_id', $entityId))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('title', 'like', "%{$escaped}%")
                        ->orWhere('original_name', 'like', "%{$escaped}%");
                });
            })
            ->latest('id')
            ->limit(500)
            ->get();

        $uploaderIds = $documents->pluck('uploaded_by')->filter()->unique()->values();
        $uploaders = $uploaderIds->isNotEmpty()
            ? User::whereIn('id', $uploaderIds)->get(['id', 'uuid', 'name', 'email'])->keyBy('id')
            : collect();

        $payload = $documents->map(fn (CompanyDocument $doc) => [
            ...$doc->toArray(),
            'uploader' => $doc->uploaded_by ? $uploaders->get($doc->uploaded_by) : null,
        ])->values();

        $folders = CompanyDocument::query()
            ->distinct()
            ->orderBy('folder')
            ->pluck('folder')
            ->values();

        return [
            'documents' => $payload,
            'folders' => $folders,
        ];
    }

    public function downloadResponse(Business $business, int $documentId): StreamedResponse
    {
        $document = CompanyDocument::findOrFail($documentId);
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
