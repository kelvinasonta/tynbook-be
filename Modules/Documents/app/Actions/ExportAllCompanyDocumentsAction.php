<?php

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Documents\Models\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use ZipArchive;

class ExportAllCompanyDocumentsAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Compress all workspace documents into a temporary ZIP archive.
     *
     * @return array{path: string, filename: string}
     */
    public function execute(
        Business $business,
        User $actor,
        ?string $ipAddress = null,
    ): array {
        $documents = CompanyDocument::query()->orderBy('folder')->orderBy('id')->get();
        if ($documents->isEmpty()) {
            abort(422, 'There are no documents in the vault to export.');
        }

        $baseTmp = tempnam(sys_get_temp_dir(), 'vault_export_');
        if ($baseTmp === false) {
            abort(500, 'Unable to create temporary export archive.');
        }
        @unlink($baseTmp);
        $zipPath = $baseTmp.'.zip';

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Unable to initialize ZIP archive.');
        }

        $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));
        $expectedPrefix = "tenants/{$business->id}/documents/";
        $usedEntryNames = [];
        $addedCount = 0;

        try {
            foreach ($documents as $document) {
                if (
                    empty($document->storage_path)
                    || ! str_starts_with($document->storage_path, $expectedPrefix)
                    || ! $disk->exists($document->storage_path)
                ) {
                    continue;
                }

                $contents = $disk->get($document->storage_path);
                if ($contents === null) {
                    continue;
                }

                $folder = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) ($document->folder ?: 'general')) ?: 'general';
                $rawName = str_replace(['"', "\r", "\n", '\\', '/'], '_', (string) ($document->original_name ?: "document-{$document->id}"));
                $entryName = $this->uniqueEntryName("{$folder}/{$rawName}", $usedEntryNames);
                $usedEntryNames[$entryName] = true;

                $zip->addFromString($entryName, $contents);
                $addedCount++;
            }
        } finally {
            $zip->close();
        }

        if ($addedCount === 0) {
            @unlink($zipPath);
            abort(404, 'No readable document files found in private vault storage.');
        }

        $this->audit->log($business, $actor, 'documents.exported_all', null, [
            'exported_count' => $addedCount,
        ], $ipAddress);

        $slug = Str::slug((string) ($business->name ?: 'workspace')) ?: 'workspace';

        return [
            'path' => $zipPath,
            'filename' => "{$slug}-vault-export-".now()->format('Y-m-d').'.zip',
        ];
    }

    /**
     * @param  array<string, bool>  $used
     */
    private function uniqueEntryName(string $candidate, array $used): string
    {
        if (! isset($used[$candidate])) {
            return $candidate;
        }

        $dotPos = strrpos($candidate, '.');
        $base = $dotPos !== false ? substr($candidate, 0, $dotPos) : $candidate;
        $ext = $dotPos !== false ? substr($candidate, $dotPos) : '';
        $counter = 2;

        while (isset($used["{$base}-{$counter}{$ext}"])) {
            $counter++;
        }

        return "{$base}-{$counter}{$ext}";
    }
}
