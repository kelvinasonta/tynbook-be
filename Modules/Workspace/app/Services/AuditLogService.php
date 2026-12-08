<?php

namespace Modules\Workspace\Services;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogService
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForBusiness(Business $business, array $filters, int $perPage): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $action = trim((string) ($filters['action'] ?? ''));
        $category = trim((string) ($filters['category'] ?? ''));
        $actorId = $filters['user_id'] ?? null;
        if (is_string($actorId) && Str::isUuid($actorId)) {
            $actorId = User::where('uuid', $actorId)->value('id') ?? 0;
        }
        $fromDate = $filters['from_date'] ?? null;
        $toDate = $filters['to_date'] ?? null;

        return AuditLog::where('business_id', $business->id)
            ->with('user:id,uuid,name,email')
            ->when($action !== '' && $action !== 'all', fn ($q) => $q->where('action', $action))
            ->when($category !== '' && $category !== 'all', fn ($q) => $q->where('action', 'like', SecurityHelpers::escapeLike($category).'%'))
            ->when($actorId !== null && $actorId !== '' && $actorId !== 'all', fn ($q) => $q->where('user_id', (int) $actorId))
            ->when($fromDate, fn ($q) => $q->whereDate('created_at', '>=', $fromDate))
            ->when($toDate, fn ($q) => $q->whereDate('created_at', '<=', $toDate))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('action', 'like', "%{$escaped}%")
                        ->orWhere('subject_type', 'like', "%{$escaped}%")
                        ->orWhere('ip_address', 'like', "%{$escaped}%")
                        ->orWhereHas('user', fn ($uq) => $uq
                            ->where('name', 'like', "%{$escaped}%")
                            ->orWhere('email', 'like', "%{$escaped}%"));
                });
            })
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return Collection<int, array{id: string|null, name: string, email: string}>
     */
    public function listActors(Business $business): Collection
    {
        return $business->users()
            ->get(['users.id', 'users.uuid', 'users.name', 'users.email'])
            ->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name, 'email' => $u->email])
            ->values();
    }

    public function streamCsv(Business $business, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $baseFilename = "collectng-audit-logs-{$business->id}-".now()->format('Y-m-d');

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

            AuditLog::where('business_id', $business->id)
                ->with('user:id,name,email')
                ->latest('id')
                ->chunk(200, function ($rows) use ($out, $business): void {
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
