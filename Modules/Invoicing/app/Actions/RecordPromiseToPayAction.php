<?php

namespace Modules\Invoicing\Actions;

use Carbon\Carbon;
use InvalidArgumentException;
use Modules\Invoicing\Events\PromiseToPayRecorded;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Contracts\PromiseToPayContract;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Throwable;

class RecordPromiseToPayAction implements PromiseToPayContract
{
    public const MAX_DEFERRAL_DAYS = 30;

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        mixed $invoice,
        string $rawDateInput,
        ?string $note = null,
    ): Invoice {
        if (! $invoice instanceof Invoice) {
            throw new InvalidArgumentException('Invalid invoice provided.');
        }
        if ($invoice->balance_kobo <= 0 || in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
            throw new InvalidArgumentException("Invoice {$invoice->invoice_number} is already paid or voided.");
        }

        $tz = $business->timezone ?: 'Africa/Lagos';
        $today = now($tz)->startOfDay();
        $targetDate = $this->parseDate($rawDateInput, $today, $tz);

        if ($targetDate->lte($today)) {
            throw new InvalidArgumentException('Please pick a future date (at least tomorrow) for your payment promise.');
        }

        if ($targetDate->gt($today->copy()->addDays(self::MAX_DEFERRAL_DAYS))) {
            throw new InvalidArgumentException('Promise-to-pay date cannot be more than '.self::MAX_DEFERRAL_DAYS.' days from today.');
        }

        $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        $invoice->update([
            'promised_pay_date' => $targetDate->toDateString(),
            'promised_pay_note' => $cleanNote,
            'promised_pay_recorded_at' => now(),
            'promise_broken_notified_at' => null,
        ]);

        $fresh = $invoice->fresh('customer');

        if ($business->owner) {
            $this->audit->log($business, $business->owner, 'invoice.promise_recorded', $fresh, [
                'invoice_number' => $fresh->invoice_number,
                'promised_pay_date' => $targetDate->toDateString(),
                'note' => $cleanNote,
            ]);
        }

        PromiseToPayRecorded::dispatch($business, $fresh, $targetDate->toDateString(), $cleanNote);

        return $fresh;
    }

    private function parseDate(string $rawInput, Carbon $today, string $tz): Carbon
    {
        $clean = trim($rawInput);
        if ($clean === '') {
            throw new InvalidArgumentException('Please enter a date (e.g. "Friday", "28 Dec", or "2026-12-28").');
        }

        if (preg_match('/^(?:\+|in\s+)?(\d{1,2})\s*(?:days?)?$/i', $clean, $m)) {
            $days = (int) $m[1];
            if ($days < 1 || $days > self::MAX_DEFERRAL_DAYS) {
                throw new InvalidArgumentException('Choose between 1 and '.self::MAX_DEFERRAL_DAYS.' days ahead.');
            }

            return $today->copy()->addDays($days);
        }

        try {
            $parsed = Carbon::parse($clean, $tz)->startOfDay();
        } catch (Throwable) {
            throw new InvalidArgumentException('Could not understand that date. Try a date like "In 3 days", "Next Friday", or "2026-12-28".');
        }

        // If user entered a bare weekday name like "Friday" that resolves to today or past, advance one week
        if ($parsed->lte($today) && preg_match('/^(monday|tuesday|wednesday|thursday|friday|saturday|sunday)$/i', $clean)) {
            $parsed = $parsed->addWeek();
        }

        return $parsed;
    }
}
