<?php

namespace Modules\Documents\Actions;

use Modules\Auth\Models\User;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Support\SecurityHelpers;

class ListCompanyDocumentsAction
{
    /**
     * @return array{documents: \Illuminate\Support\Collection<int, array<string, mixed>>, folders: \Illuminate\Support\Collection<int, string>}
     */
    public function execute(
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

    public function findById(int $documentId): CompanyDocument
    {
        return CompanyDocument::findOrFail($documentId);
    }
}
