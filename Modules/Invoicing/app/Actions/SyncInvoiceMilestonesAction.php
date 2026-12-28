<?php

namespace Modules\Invoicing\Actions;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceMilestone;

class SyncInvoiceMilestonesAction
{
    /**
     * @param  list<array<string, mixed>>  $milestones
     * @return list<InvoiceMilestone>
     */
    public function execute(Invoice $invoice, array $milestones): array
    {
        if ($milestones === []) {
            $invoice->milestones()->delete();

            return [];
        }

        $targetKobo = (int) ($invoice->net_payable_kobo ?: $invoice->total_kobo);
        if ($targetKobo <= 0) {
            throw new InvalidArgumentException('Cannot attach milestones to a zero-value invoice.');
        }

        $prepared = [];
        $runningKobo = 0;
        $count = count($milestones);

        foreach ($milestones as $idx => $raw) {
            $title = trim((string) ($raw['title'] ?? ''));
            if ($title === '') {
                throw new InvalidArgumentException('Each milestone requires a title.');
            }

            $pct = isset($raw['percentage']) && is_numeric($raw['percentage'])
                ? round((float) $raw['percentage'], 2)
                : null;

            $amt = isset($raw['amount_kobo']) && is_numeric($raw['amount_kobo'])
                ? (int) $raw['amount_kobo']
                : ($pct !== null ? (int) round(($targetKobo * $pct) / 100) : 0);

            if ($amt <= 0) {
                throw new InvalidArgumentException("Milestone \"{$title}\" must have a positive amount.");
            }

            // Adjust final milestone by up to ₦1 (100 kobo) when percentages round slightly
            if ($idx === $count - 1 && $pct !== null && abs(($runningKobo + $amt) - $targetKobo) <= 100) {
                $amt = max(1, $targetKobo - $runningKobo);
            }

            $runningKobo += $amt;
            $dueDate = ! empty($raw['due_date'])
                ? Carbon::parse((string) $raw['due_date'])->toDateString()
                : $invoice->due_date?->toDateString();

            $prepared[] = [
                'sort_order' => $idx + 1,
                'title' => $title,
                'percentage' => $pct ?? round(($amt / $targetKobo) * 100, 2),
                'amount_kobo' => $amt,
                'due_date' => $dueDate,
            ];
        }

        if ($runningKobo !== $targetKobo) {
            throw new InvalidArgumentException('Milestone amounts must equal the invoice net payable total.');
        }

        return DB::transaction(function () use ($invoice, $prepared): array {
            $invoice->milestones()->delete();

            $created = [];
            foreach ($prepared as $row) {
                $created[] = InvoiceMilestone::create([
                    'business_id' => $invoice->business_id,
                    'invoice_id' => $invoice->id,
                    'sort_order' => $row['sort_order'],
                    'title' => $row['title'],
                    'percentage' => $row['percentage'],
                    'amount_kobo' => $row['amount_kobo'],
                    'paid_kobo' => 0,
                    'due_date' => $row['due_date'],
                    'status' => InvoiceMilestone::STATUS_PENDING,
                ]);
            }

            $this->reconcilePaidAmounts($invoice);

            return $created;
        });
    }

    public function reconcilePaidAmounts(Invoice $invoice): void
    {
        $milestones = $invoice->milestones()->orderBy('sort_order')->get();
        if ($milestones->isEmpty()) {
            return;
        }

        $remainingPaid = (int) $invoice->paid_kobo + (int) $invoice->credit_note_total_kobo;
        $today = now()->startOfDay();

        foreach ($milestones as $milestone) {
            $amt = (int) $milestone->amount_kobo;
            $applied = min($amt, max(0, $remainingPaid));
            $remainingPaid = max(0, $remainingPaid - $applied);

            $status = InvoiceMilestone::STATUS_PENDING;
            $paidAt = $milestone->paid_at;

            if ($applied >= $amt) {
                $status = InvoiceMilestone::STATUS_PAID;
                $paidAt = $paidAt ?? now();
            } elseif ($applied > 0) {
                $status = InvoiceMilestone::STATUS_PARTIAL;
                $paidAt = null;
            } elseif ($milestone->due_date && $milestone->due_date->lt($today)) {
                $status = InvoiceMilestone::STATUS_OVERDUE;
                $paidAt = null;
            }

            $milestone->update([
                'paid_kobo' => $applied,
                'status' => $status,
                'paid_at' => $paidAt,
            ]);
        }
    }
}
