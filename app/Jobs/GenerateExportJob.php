<?php

namespace App\Jobs;

use Modules\Shared\Models\ExportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Modules\Customers\Services\CustomerExportService;
use Modules\Invoicing\Services\InvoiceExportService;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Support\SpreadsheetExporter;
use Throwable;

class GenerateExportJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $exportJobId,
    ) {}

    public function uniqueId(): string
    {
        return 'export_job:'.$this->exportJobId;
    }

    public function handle(
        CustomerExportService $customerExporter,
        InvoiceExportService $invoiceExporter,
        InAppNotificationService $notifications,
    ): void {
        $job = ExportJob::with(['business', 'user'])->find($this->exportJobId);
        if (! $job || ! $job->business || ! $job->user) {
            return;
        }

        $job->update(['status' => ExportJob::STATUS_PROCESSING]);

        try {
            $options = $job->filters ?? [];
            $options['format'] = $job->format;

            $payload = match ($job->resource) {
                'customers' => $customerExporter->buildPayload($job->business, $options),
                'invoices' => $invoiceExporter->buildPayload($job->business, $options),
                default => throw new \InvalidArgumentException("Unsupported export resource: {$job->resource}"),
            };

            $relativePath = "exports/{$job->business_id}/{$job->uuid}.{$job->format}";
            $absolutePath = Storage::disk('local')->path($relativePath);

            if ($job->format === 'xlsx') {
                SpreadsheetExporter::writeXlsxFile(
                    $absolutePath,
                    $payload['sheetName'],
                    $payload['headers'],
                    $payload['rows']
                );
            } else {
                SpreadsheetExporter::writeCsvFile(
                    $absolutePath,
                    $payload['headers'],
                    $payload['rows']
                );
            }

            $rowCount = count($payload['rows']);
            $retentionHours = max(1, (int) config('exports.retention_hours', 48));

            $job->update([
                'status' => ExportJob::STATUS_READY,
                'filename' => $payload['filename'],
                'file_path' => $relativePath,
                'row_count' => $rowCount,
                'completed_at' => now(),
                'expires_at' => now()->addHours($retentionHours),
            ]);

            $resourceLabel = $job->resource === 'customers' ? 'contacts' : 'invoices';
            $formatUpper = strtoupper($job->format);

            $notifications->notify(
                business: $job->business,
                type: 'export.ready',
                title: 'Your export is ready',
                body: "{$rowCount} {$resourceLabel} exported as {$formatUpper}. Ready to download.",
                userId: $job->user_id,
                actorId: $job->user_id,
                severity: 'success',
                actionUrl: '/data-ownership',
                entityType: 'export_job',
                entityId: $job->id,
                metadata: [
                    'export_job_uuid' => $job->uuid,
                    'resource' => $job->resource,
                    'format' => $job->format,
                    'row_count' => $rowCount,
                    'filename' => $payload['filename'],
                ],
            );

            \App\Events\DataExportCompletedEvent::dispatch($job->fresh(['business', 'user']), $payload['filename']);
        } catch (Throwable $e) {
            $job->update([
                'status' => ExportJob::STATUS_FAILED,
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            $notifications->notify(
                business: $job->business,
                type: 'export.failed',
                title: 'Export failed',
                body: 'We could not complete your background export. Please try again.',
                userId: $job->user_id,
                actorId: $job->user_id,
                severity: 'error',
                actionUrl: '/data-ownership',
                entityType: 'export_job',
                entityId: $job->id,
            );

            \App\Events\DataExportFailedEvent::dispatch(
                $job->fresh(['business', 'user']),
                mb_substr($e->getMessage(), 0, 300),
            );

            throw $e;
        }
    }
}
