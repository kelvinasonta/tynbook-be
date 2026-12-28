<?php

namespace Modules\Customers\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class BulkDeleteCustomersAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<int|string>  $ids
     * @return array{deleted_count: int, skipped_count: int}
     */
    public function execute(Business $business, User $actor, array $ids, ?string $ipAddress = null): array
    {
        $intIds = [];
        $uuidIds = [];

        foreach ($ids as $raw) {
            if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                $intIds[] = (int) $raw;
            } elseif (is_string($raw) && $raw !== '') {
                $uuidIds[] = $raw;
            }
        }

        $intIds = array_values(array_unique($intIds));
        $uuidIds = array_values(array_unique($uuidIds));

        $result = DB::transaction(function () use ($business, $intIds, $uuidIds): array {
            if ($intIds === [] && $uuidIds === []) {
                return ['deleted_count' => 0, 'skipped_count' => 0, 'deleted_ids' => []];
            }

            $customers = Customer::where('business_id', $business->id)
                ->where(function ($q) use ($intIds, $uuidIds): void {
                    if ($intIds !== []) {
                        $q->whereIn('id', $intIds);
                    }
                    if ($uuidIds !== []) {
                        $intIds !== [] ? $q->orWhereIn('uuid', $uuidIds) : $q->whereIn('uuid', $uuidIds);
                    }
                })
                ->withCount('invoices')
                ->get();

            $deletableIds = $customers
                ->filter(fn (Customer $c) => (int) $c->invoices_count === 0)
                ->pluck('id')
                ->all();

            $skippedCount = $customers->count() - count($deletableIds);

            if ($deletableIds !== []) {
                Customer::where('business_id', $business->id)
                    ->whereIn('id', $deletableIds)
                    ->delete();
            }

            return [
                'deleted_count' => count($deletableIds),
                'skipped_count' => $skippedCount,
                'deleted_ids' => $deletableIds,
            ];
        });

        if ($result['deleted_count'] > 0) {
            $this->audit->log($business, $actor, 'customer.bulk_deleted', null, [
                'deleted_count' => $result['deleted_count'],
                'skipped_count' => $result['skipped_count'],
                'deleted_ids' => $result['deleted_ids'],
            ], $ipAddress);
        }

        return [
            'deleted_count' => $result['deleted_count'],
            'skipped_count' => $result['skipped_count'],
        ];
    }
}
