<?php

namespace Modules\Workspace\Actions;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;

class QueryAuditLogsAction
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(Business $business, array $filters, int $perPage): LengthAwarePaginator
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
            ->when($category !== '' && $category !== 'all', fn ($q) => $q->where('action', 'like', SecurityHelpers::escapeLike($category) . '%'))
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

    public function chunkForExport(Business $business, Closure $callback): void
    {
        AuditLog::where('business_id', $business->id)
            ->with('user:id,name,email')
            ->latest('id')
            ->chunk(200, $callback);
    }

    public function countForBusiness(Business $business): int
    {
        return AuditLog::where('business_id', $business->id)->count();
    }
}
