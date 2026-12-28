<?php

namespace Modules\Workspace\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Shared\Models\ExportJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Actions\ManageExportJobsAction;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportJobController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ManageExportJobsAction $exportJobs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['customers.export', 'invoices.export', 'reports.export']);

        return response()->json([
            'export_jobs' => $this->exportJobs->listForBusiness($business),
        ]);
    }

    public function download(Request $request, ExportJob $exportJob): StreamedResponse|JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($exportJob->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['customers.export', 'invoices.export', 'reports.export']);

        if ($exportJob->expires_at && $exportJob->expires_at->isPast()) {
            $this->exportJobs->markExpired($exportJob);

            return response()->json(['message' => 'This export has expired. Please generate a new export.'], 410);
        }

        if ($exportJob->status !== ExportJob::STATUS_READY || ! $exportJob->file_path) {
            return response()->json(['message' => 'This export is not ready for download yet.'], 409);
        }

        if (! Storage::disk('local')->exists($exportJob->file_path)) {
            return response()->json(['message' => 'Export file is no longer available on disk.'], 404);
        }

        $contentType = $exportJob->format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';

        $filename = $exportJob->filename ?: PlatformBrand::slug()."-{$exportJob->resource}.{$exportJob->format}";

        return Storage::disk('local')->download($exportJob->file_path, $filename, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
