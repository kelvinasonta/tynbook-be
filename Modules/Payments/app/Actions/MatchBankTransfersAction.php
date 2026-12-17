<?php

namespace Modules\Payments\Actions;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Models\Payment;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class MatchBankTransfersAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, Invoice>
     */
    public function openInvoicesForBusiness(Business $business): Collection
    {
        return Invoice::query()
            ->where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->with('customer:id,uuid,name,company_name,bank_account_number,bank_name')
            ->orderBy('due_date')
            ->limit(500)
            ->get()
            ->filter(fn (Invoice $inv) => $inv->balance_kobo > 0)
            ->values();
    }

    /**
     * @param  array<int, array<string, mixed>>  $matches
     * @return array<int, Payment>
     */
    public function applyMatches(Business $business, User $actor, array $matches, ?string $ipAddress = null): array
    {
        $recorded = [];

        DB::transaction(function () use ($business, $actor, $matches, $ipAddress, &$recorded): void {
            foreach ($matches as $row) {
                $invoiceId = (int) ($row['invoice_id'] ?? 0);
                $amountKobo = (int) ($row['amount_kobo'] ?? 0);
                if ($invoiceId <= 0 || $amountKobo <= 0) {
                    continue;
                }

                $invoice = Invoice::where('business_id', $business->id)
                    ->whereKey($invoiceId)
                    ->with('customer')
                    ->lockForUpdate()
                    ->first();

                if (! $invoice || $invoice->document_type !== Invoice::DOC_INVOICE || $invoice->balance_kobo <= 0) {
                    continue;
                }

                $reference = trim((string) ($row['reference'] ?? ''));
                if ($reference !== '' && Payment::where('business_id', $business->id)->where('reference', $reference)->exists()) {
                    continue;
                }

                $appliedAmount = min($amountKobo, (int) $invoice->balance_kobo);
                $senderAccount = preg_replace('/\D+/', '', (string) ($row['sender_account_number'] ?? '')) ?: null;

                $payment = $this->invoiceService->recordPayment(
                    $invoice,
                    [
                        'amount_kobo' => $appliedAmount,
                        'method' => 'bank_transfer',
                        'reference' => $reference !== '' ? $reference : 'MATCH-' . strtoupper(Str::random(8)),
                        'payer_name' => trim((string) ($row['sender_name'] ?? '')) ?: ($invoice->customer?->company_name ?: $invoice->customer?->name),
                        'notes' => trim((string) ($row['narration'] ?? 'Matched from bank transfer account/statement')),
                        'paid_at' => ! empty($row['paid_at']) ? Carbon::parse((string) $row['paid_at']) : now(),
                    ],
                    Payment::STATUS_CONFIRMED,
                    $actor
                );

                if (
                    ! empty($row['save_account_to_customer'])
                    && $senderAccount !== null
                    && strlen($senderAccount) >= 6
                    && $invoice->customer
                    && empty($invoice->customer->bank_account_number)
                ) {
                    $invoice->customer->update(['bank_account_number' => Str::limit($senderAccount, 24, '')]);
                }

                $this->audit->log($business, $actor, 'payment.bank_transfer_matched', $payment, [
                    'invoice_number' => $invoice->invoice_number,
                    'amount_kobo' => $appliedAmount,
                    'sender_account_number' => $senderAccount,
                    'reference' => $payment->reference,
                ], $ipAddress);

                $recorded[] = $payment;
            }
        });

        return $recorded;
    }
}
