<?php

namespace Modules\Invoicing\Services;

use Modules\Shared\Services\Money;

use Modules\Shared\Services\AuditLogger;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentTermsAdjustmentService
{
    public function __construct(
        private readonly ?AuditLogger $audit = null,
    ) {}

    /**
     * Resolve and validate early payment discount & late fee terms for a new or draft invoice.
     * Explicit keys in $input override organization defaults on $business.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *   early_discount_enabled: bool,
     *   early_discount_rate: float,
     *   early_discount_days: int,
     *   early_discount_deadline: string|null,
     *   late_fee_enabled: bool,
     *   late_fee_type: string,
     *   late_fee_value: float,
     *   late_fee_fixed_kobo: int,
     *   late_fee_grace_days: int,
     *   late_fee_max_kobo: int|null
     * }
     */
    public function resolveInvoiceTerms(Business $business, array $input): array
    {
        $terms = $this->normalizeAndValidateTerms($business, $input);

        $earlyEnabled = $terms['early_discount_enabled'];
        $earlyDays = $terms['early_discount_days'];
        $deadline = null;

        if ($earlyEnabled) {
            if (! empty($input['early_discount_deadline']) && ! array_key_exists('early_discount_days', $input)) {
                $deadline = Carbon::parse((string) $input['early_discount_deadline'])->toDateString();
            } else {
                $issueDate = ! empty($input['issue_date'])
                    ? Carbon::parse((string) $input['issue_date'])->startOfDay()
                    : now()->startOfDay();
                $deadline = $issueDate->copy()->addDays($earlyDays)->toDateString();
            }
        }

        $lateEnabled = $terms['late_fee_enabled'];
        $lateType = $terms['late_fee_type'];

        return [
            'early_discount_enabled' => $earlyEnabled,
            'early_discount_rate' => $earlyEnabled ? $terms['early_discount_rate'] : 0.0,
            'early_discount_days' => $earlyEnabled ? $earlyDays : 0,
            'early_discount_deadline' => $deadline,
            'late_fee_enabled' => $lateEnabled,
            'late_fee_type' => $lateType,
            'late_fee_value' => ($lateEnabled && $lateType === 'percent') ? $terms['late_fee_value'] : 0.0,
            'late_fee_fixed_kobo' => ($lateEnabled && $lateType === 'fixed') ? $terms['late_fee_fixed_kobo'] : 0,
            'late_fee_grace_days' => $lateEnabled ? $terms['late_fee_grace_days'] : 0,
            'late_fee_max_kobo' => $lateEnabled ? $terms['late_fee_max_kobo'] : null,
        ];
    }

    /**
     * Evaluate and apply an early payment discount inside a DB transaction on a locked invoice.
     *
     * @return array{applied: bool, discount_kobo: int}
     */
    public function applyEarlyDiscountIfEligible(
        Invoice $lockedInvoice,
        int $confirmedKobo,
        ?Carbon $settlementAt = null,
        ?User $actor = null
    ): array {
        if ($lockedInvoice->document_type !== Invoice::DOC_INVOICE
            || $lockedInvoice->status === Invoice::STATUS_VOID) {
            return ['applied' => false, 'discount_kobo' => 0];
        }

        if (! $lockedInvoice->early_discount_enabled
            || (float) $lockedInvoice->early_discount_rate <= 0
            || (int) $lockedInvoice->early_discount_kobo !== 0
            || (int) $lockedInvoice->late_fee_kobo !== 0
            || ! $lockedInvoice->early_discount_deadline) {
            return ['applied' => false, 'discount_kobo' => 0];
        }

        $settlement = $settlementAt ? $settlementAt->copy() : now();
        $deadlineEndOfDay = $lockedInvoice->early_discount_deadline->copy()->endOfDay();
        if ($settlement->gt($deadlineEndOfDay)) {
            return ['applied' => false, 'discount_kobo' => 0];
        }

        $netPayable = (int) $lockedInvoice->net_payable_kobo;
        $potentialDiscount = Money::percentOf($netPayable, (float) $lockedInvoice->early_discount_rate);
        $requiredWithDiscount = max(0, $netPayable - $potentialDiscount);

        if ($potentialDiscount <= 0 || $confirmedKobo < $requiredWithDiscount) {
            return ['applied' => false, 'discount_kobo' => 0];
        }

        $lockedInvoice->update([
            'early_discount_kobo' => $potentialDiscount,
            'early_discount_applied_at' => now(),
        ]);

        $lockedInvoice->loadMissing('business');
        $this->auditLogger()->log(
            $lockedInvoice->business,
            $actor,
            'invoice.early_discount_applied',
            $lockedInvoice,
            [
                'invoice_number' => $lockedInvoice->invoice_number,
                'early_discount_rate' => (float) $lockedInvoice->early_discount_rate,
                'early_discount_kobo' => $potentialDiscount,
                'confirmed_kobo' => $confirmedKobo,
                'net_payable_kobo' => $netPayable,
                'effective_payable_kobo' => $requiredWithDiscount,
                'early_discount_deadline' => $lockedInvoice->early_discount_deadline->toDateString(),
                'settlement_at' => $settlement->toIso8601String(),
            ]
        );

        return ['applied' => true, 'discount_kobo' => $potentialDiscount];
    }

    /**
     * Apply an overdue late fee to a formal invoice inside a locked DB transaction.
     */
    public function applyLateFeeToInvoice(
        Invoice $invoice,
        ?User $actor = null,
        ?string $reason = null,
        ?string $ipAddress = null
    ): Invoice {
        return DB::transaction(function () use ($invoice, $actor, $reason, $ipAddress): Invoice {
            $locked = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->document_type !== Invoice::DOC_INVOICE) {
                throw new InvalidArgumentException('Late fees can only be applied to formal invoices.');
            }

            if (in_array($locked->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID, Invoice::STATUS_PAID], true)) {
                throw new InvalidArgumentException('Cannot apply a late fee to a draft, voided, or fully paid invoice.');
            }

            if (! $locked->late_fee_enabled) {
                throw new InvalidArgumentException('Late fee rules are not enabled for this invoice.');
            }

            if ($locked->late_fee_applied_at !== null || (int) $locked->late_fee_kobo > 0) {
                throw new InvalidArgumentException('A late fee has already been applied to this invoice.');
            }

            $outstanding = max(0, (int) $locked->net_payable_kobo - (int) $locked->early_discount_kobo - (int) $locked->paid_kobo);
            if ($outstanding <= 0) {
                throw new InvalidArgumentException('Cannot apply a late fee to an invoice with zero remaining balance.');
            }

            if (! $locked->due_date) {
                throw new InvalidArgumentException('Cannot apply a late fee to an invoice without a due date.');
            }

            $graceCutoff = $locked->due_date->copy()->startOfDay()->addDays(max(0, (int) $locked->late_fee_grace_days));
            if (! now()->startOfDay()->gt($graceCutoff)) {
                throw new InvalidArgumentException('Invoice is still within its due date or late fee grace period.');
            }

            if ($locked->late_fee_type === 'fixed') {
                $fee = max(0, (int) $locked->late_fee_fixed_kobo);
            } else {
                $fee = Money::percentOf($outstanding, (float) $locked->late_fee_value);
            }

            if ($locked->late_fee_max_kobo !== null && (int) $locked->late_fee_max_kobo > 0) {
                $fee = min($fee, (int) $locked->late_fee_max_kobo);
            }

            if ($fee <= 0) {
                throw new InvalidArgumentException('Computed late fee amount is zero; check late fee configuration.');
            }

            $locked->update([
                'late_fee_kobo' => $fee,
                'late_fee_applied_at' => now(),
                'status' => Invoice::STATUS_OVERDUE,
            ]);

            $locked->loadMissing('business');
            $this->auditLogger()->log(
                $locked->business,
                $actor,
                'invoice.late_fee_applied',
                $locked,
                [
                    'invoice_number' => $locked->invoice_number,
                    'late_fee_type' => $locked->late_fee_type,
                    'late_fee_value' => (float) $locked->late_fee_value,
                    'late_fee_fixed_kobo' => (int) $locked->late_fee_fixed_kobo,
                    'late_fee_grace_days' => (int) $locked->late_fee_grace_days,
                    'late_fee_max_kobo' => $locked->late_fee_max_kobo,
                    'late_fee_kobo' => $fee,
                    'net_payable_kobo' => (int) $locked->net_payable_kobo,
                    'paid_kobo' => (int) $locked->paid_kobo,
                    'effective_payable_kobo' => $locked->effective_payable_kobo,
                    'reason' => $reason ?: ($actor ? 'Manual late fee application' : 'Automated overdue late fee schedule'),
                ],
                $ipAddress
            );

            return $locked->fresh(['customer', 'template', 'items', 'payments']);
        });
    }

    /**
     * Scan overdue unpaid/partial formal invoices eligible for automatic late fee application
     * and apply fees idempotently.
     */
    public function applyOverdueLateFees(?Business $business = null): int
    {
        $today = now()->startOfDay();
        $appliedCount = 0;

        $query = Invoice::query()
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->where('late_fee_enabled', true)
            ->whereNull('late_fee_applied_at')
            ->where('late_fee_kobo', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today->toDateString());

        if ($business !== null) {
            $query->where('business_id', $business->id);
        }

        $candidates = $query->get();

        foreach ($candidates as $candidate) {
            if ($candidate->balance_kobo <= 0) {
                continue;
            }

            $graceCutoff = $candidate->due_date->copy()->startOfDay()->addDays(max(0, (int) $candidate->late_fee_grace_days));
            if (! $today->gt($graceCutoff)) {
                continue;
            }

            try {
                $this->applyLateFeeToInvoice($candidate, null, 'Automated overdue late fee schedule');
                $appliedCount++;
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $appliedCount;
    }

    /**
     * Guard against silently mutating payment adjustment terms on already issued obligations.
     */
    public function guardDraftTermModification(Invoice $invoice): void
    {
        if ($invoice->status !== Invoice::STATUS_DRAFT) {
            throw new InvalidArgumentException(
                'Cannot silently modify early discount or late fee terms on an already issued obligation.'
            );
        }
    }

    /**
     * Update organization-level default early discount & late fee rules without mutating existing invoices.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateOrganizationDefaultTerms(
        Business $business,
        array $data,
        User $actor,
        ?string $ipAddress = null
    ): Business {
        return DB::transaction(function () use ($business, $data, $actor, $ipAddress): Business {
            $locked = Business::where('id', $business->id)->lockForUpdate()->firstOrFail();

            $normalized = $this->normalizeAndValidateTerms($locked, $data);

            $before = [
                'early_discount_enabled' => (bool) $locked->early_discount_enabled,
                'early_discount_rate' => (float) $locked->early_discount_rate,
                'early_discount_days' => (int) $locked->early_discount_days,
                'late_fee_enabled' => (bool) $locked->late_fee_enabled,
                'late_fee_type' => (string) $locked->late_fee_type,
                'late_fee_value' => (float) $locked->late_fee_value,
                'late_fee_fixed_kobo' => (int) $locked->late_fee_fixed_kobo,
                'late_fee_grace_days' => (int) $locked->late_fee_grace_days,
                'late_fee_max_kobo' => $locked->late_fee_max_kobo !== null ? (int) $locked->late_fee_max_kobo : null,
            ];

            $locked->update($normalized);

            $this->auditLogger()->log(
                $locked,
                $actor,
                'business.payment_terms_updated',
                $locked,
                [
                    'before' => $before,
                    'after' => $normalized,
                ],
                $ipAddress
            );

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *   early_discount_enabled: bool,
     *   early_discount_rate: float,
     *   early_discount_days: int,
     *   late_fee_enabled: bool,
     *   late_fee_type: string,
     *   late_fee_value: float,
     *   late_fee_fixed_kobo: int,
     *   late_fee_grace_days: int,
     *   late_fee_max_kobo: int|null
     * }
     */
    private function normalizeAndValidateTerms(Business $business, array $input): array
    {
        $earlyEnabled = (array_key_exists('early_discount_enabled', $input) && $input['early_discount_enabled'] !== null)
            ? filter_var($input['early_discount_enabled'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $business->early_discount_enabled;

        $earlyRate = (array_key_exists('early_discount_rate', $input) && $input['early_discount_rate'] !== null)
            ? (float) $input['early_discount_rate']
            : (float) $business->early_discount_rate;

        $earlyDays = (array_key_exists('early_discount_days', $input) && $input['early_discount_days'] !== null)
            ? (int) $input['early_discount_days']
            : (int) $business->early_discount_days;

        if ($earlyRate < 0 || $earlyRate > 50) {
            throw new InvalidArgumentException('Early payment discount rate must be between 0% and 50%.');
        }

        if ($earlyDays < 0 || $earlyDays > 60) {
            throw new InvalidArgumentException('Early payment discount window must be between 0 and 60 days.');
        }

        $lateEnabled = (array_key_exists('late_fee_enabled', $input) && $input['late_fee_enabled'] !== null)
            ? filter_var($input['late_fee_enabled'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $business->late_fee_enabled;

        $lateType = (array_key_exists('late_fee_type', $input) && $input['late_fee_type'] !== null)
            ? (string) $input['late_fee_type']
            : (string) ($business->late_fee_type ?: 'percent');

        if (! in_array($lateType, ['percent', 'fixed'], true)) {
            throw new InvalidArgumentException('Late fee type must be either percent or fixed.');
        }

        $lateValue = (array_key_exists('late_fee_value', $input) && $input['late_fee_value'] !== null)
            ? (float) $input['late_fee_value']
            : (float) $business->late_fee_value;

        $lateFixedKobo = (array_key_exists('late_fee_fixed_kobo', $input) && $input['late_fee_fixed_kobo'] !== null)
            ? (int) $input['late_fee_fixed_kobo']
            : (int) $business->late_fee_fixed_kobo;

        $lateGraceDays = (array_key_exists('late_fee_grace_days', $input) && $input['late_fee_grace_days'] !== null)
            ? (int) $input['late_fee_grace_days']
            : (int) $business->late_fee_grace_days;

        if (array_key_exists('late_fee_max_kobo', $input)) {
            $lateMaxKobo = ($input['late_fee_max_kobo'] !== null && $input['late_fee_max_kobo'] !== '')
                ? (int) $input['late_fee_max_kobo']
                : null;
        } else {
            $lateMaxKobo = $business->late_fee_max_kobo !== null ? (int) $business->late_fee_max_kobo : null;
        }

        if ($lateValue < 0 || ($lateType === 'percent' && $lateValue > 50)) {
            throw new InvalidArgumentException('Late fee percentage must be between 0% and 50%.');
        }

        if ($lateFixedKobo < 0) {
            throw new InvalidArgumentException('Fixed late fee amount cannot be negative.');
        }

        if ($lateGraceDays < 0 || $lateGraceDays > 90) {
            throw new InvalidArgumentException('Late fee grace period must be between 0 and 90 days.');
        }

        if ($lateMaxKobo !== null && $lateMaxKobo < 0) {
            throw new InvalidArgumentException('Maximum late fee cap cannot be negative.');
        }

        return [
            'early_discount_enabled' => $earlyEnabled,
            'early_discount_rate' => round($earlyRate, 2),
            'early_discount_days' => $earlyDays,
            'late_fee_enabled' => $lateEnabled,
            'late_fee_type' => $lateType,
            'late_fee_value' => round($lateValue, 2),
            'late_fee_fixed_kobo' => $lateFixedKobo,
            'late_fee_grace_days' => $lateGraceDays,
            'late_fee_max_kobo' => $lateMaxKobo,
        ];
    }

    private function auditLogger(): AuditLogger
    {
        return $this->audit ?? app(AuditLogger::class);
    }
}
