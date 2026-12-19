<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceItem;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class BulkDeleteDraftDocumentsAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<int|string>  $ids
     * @return array{deleted_count: int, skipped_count: int}
     */
    public function execute(
        Business $business,
        User $actor,
        array $ids,
        bool $quotesOnly = false,
        ?string $ipAddress = null,
    ): array {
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

        $result = DB::transaction(function () use ($business, $intIds, $uuidIds, $quotesOnly): array {
            if ($intIds === [] && $uuidIds === []) {
                return ['deleted_count' => 0, 'skipped_count' => 0, 'deleted_ids' => []];
            }

            $docs = Invoice::where('business_id', $business->id)
                ->when(
                    $quotesOnly,
                    fn ($q) => $q->whereIn('document_type', [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA]),
                    fn ($q) => $q->where('document_type', Invoice::DOC_INVOICE)
                )
                ->where(function ($q) use ($intIds, $uuidIds): void {
                    if ($intIds !== []) {
                        $q->whereIn('id', $intIds);
                    }
                    if ($uuidIds !== []) {
                        $intIds !== [] ? $q->orWhereIn('uuid', $uuidIds) : $q->whereIn('uuid', $uuidIds);
                    }
                })
                ->withCount(['payments', 'receipts'])
                ->get();

            $deletableIds = $docs
                ->filter(fn (Invoice $doc) => $doc->status === Invoice::STATUS_DRAFT
                    && (int) ($doc->paid_kobo ?? 0) === 0
                    && (int) $doc->payments_count === 0
                    && (int) $doc->receipts_count === 0)
                ->pluck('id')
                ->all();

            $skippedCount = $docs->count() - count($deletableIds);

            if ($deletableIds !== []) {
                InvoiceItem::whereIn('invoice_id', $deletableIds)->delete();
                Invoice::where('business_id', $business->id)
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
            $event = $quotesOnly ? 'quote.bulk_drafts_deleted' : 'invoice.bulk_drafts_deleted';
            $this->audit->log($business, $actor, $event, null, [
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
