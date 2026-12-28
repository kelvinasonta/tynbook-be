<?php

namespace Modules\Workspace\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Modules\Workspace\Actions\QueryAuditLogsAction;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogService
{
    public function __construct(
        private readonly QueryAuditLogsAction $auditLogs,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForBusiness(Business $business, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->auditLogs->paginate($business, $filters, $perPage);
    }

    /**
     * @return Collection<int, array{id: string|null, name: string, email: string}>
     */
    public function listActors(Business $business): Collection
    {
        return $this->auditLogs->listActors($business);
    }

    public function streamCsv(Business $business, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $baseFilename = PlatformBrand::slug()."-audit-logs-{$business->id}-" . now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Audit Logs', $format, function ($out) use ($business): void {
            fputcsv($out, [
                'ID',
                'Timestamp',
                'Organization ID',
                'Actor',
                'Actor Email',
                'Action',
                'Subject Type',
                'Subject ID',
                'IP Address',
                'Changes & Details',
            ]);

            $this->auditLogs->chunkForExport($business, function ($rows) use ($out, $business): void {
                foreach ($rows as $log) {
                    fputcsv($out, [
                        $log->id,
                        $log->created_at?->toIso8601String(),
                        $business->id,
                        SecurityHelpers::sanitizeCsvCell($log->user?->name ?? ($log->metadata['actor_name'] ?? 'System')),
                        SecurityHelpers::sanitizeCsvCell($log->user?->email ?? ($log->metadata['actor_email'] ?? '')),
                        SecurityHelpers::sanitizeCsvCell($log->action),
                        SecurityHelpers::sanitizeCsvCell($log->subject_type),
                        $log->subject_id,
                        SecurityHelpers::sanitizeCsvCell($log->ip_address),
                        SecurityHelpers::sanitizeCsvCell(json_encode($log->metadata ?? [])),
                    ]);
                }
            });
        });
    }
}
