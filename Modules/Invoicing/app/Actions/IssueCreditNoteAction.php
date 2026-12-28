<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\CreditNote;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class IssueCreditNoteAction
{
    public function __construct(
        private readonly SyncInvoiceMilestonesAction $milestones,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{reason: string, amount_kobo: int, vat_kobo?: int, wht_kobo?: int}  $data
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        array $data,
        ?string $ipAddress = null,
    ): CreditNote {
        $totalKobo = (int) $data['amount_kobo'];
        if ($totalKobo <= 0) {
            throw new InvalidArgumentException('Credit note amount must be greater than zero.');
        }

        $vatKobo = max(0, (int) ($data['vat_kobo'] ?? 0));
        $whtKobo = max(0, (int) ($data['wht_kobo'] ?? 0));
        $subtotalKobo = max(0, $totalKobo - $vatKobo + $whtKobo);

        $creditNote = DB::transaction(function () use ($business, $invoice, $actor, $data, $totalKobo, $subtotalKobo, $vatKobo, $whtKobo): CreditNote {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($lockedInvoice->document_type !== Invoice::DOC_INVOICE) {
                throw new InvalidArgumentException('Credit notes can only be issued against invoices.');
            }

            if (in_array($lockedInvoice->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID], true)) {
                throw new InvalidArgumentException('Cannot issue a credit note on a draft or voided invoice.');
            }

            $balanceKobo = (int) $lockedInvoice->balance_kobo;
            if ($totalKobo > $balanceKobo) {
                throw new InvalidArgumentException('Credit note amount cannot exceed the remaining invoice balance.');
            }

            $year = now()->format('Y');
            $seq = CreditNote::where('business_id', $business->id)->count() + 1;
            $number = sprintf('CN-%s-%04d', $year, $seq);

            while (CreditNote::where('business_id', $business->id)->where('credit_note_number', $number)->exists()) {
                $seq++;
                $number = sprintf('CN-%s-%04d', $year, $seq);
            }

            $cn = CreditNote::create([
                'business_id' => $business->id,
                'invoice_id' => $lockedInvoice->id,
                'customer_id' => $lockedInvoice->customer_id,
                'issued_by_user_id' => $actor->id,
                'credit_note_number' => $number,
                'reason' => trim($data['reason']),
                'subtotal_kobo' => $subtotalKobo,
                'vat_kobo' => $vatKobo,
                'wht_kobo' => $whtKobo,
                'total_kobo' => $totalKobo,
                'issued_at' => now(),
            ]);

            $lockedInvoice->credit_note_total_kobo = (int) $lockedInvoice->credit_note_total_kobo + $totalKobo;
            if ($lockedInvoice->balance_kobo <= 0) {
                $lockedInvoice->status = Invoice::STATUS_PAID;
                $lockedInvoice->paid_at = $lockedInvoice->paid_at ?? now();
            }
            $lockedInvoice->save();

            $this->milestones->reconcilePaidAmounts($lockedInvoice);

            return $cn;
        });

        $this->audit->log($business, $actor, 'invoice.credit_note_issued', $invoice, [
            'credit_note_number' => $creditNote->credit_note_number,
            'total_kobo' => $creditNote->total_kobo,
            'reason' => $creditNote->reason,
        ], $ipAddress);

        return $creditNote;
    }
}
